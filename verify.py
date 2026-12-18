"""Integration checks for the warehouse application. Run with Python 3."""
import base64
from concurrent.futures import ThreadPoolExecutor
from contextlib import closing
from html.parser import HTMLParser
from http.client import HTTPConnection
import os
from pathlib import Path
import socket
import sqlite3
from subprocess import DEVNULL, Popen, run
import tempfile
import time
from urllib.parse import parse_qs, urlencode, urlsplit
from uuid import uuid4


class Document(HTMLParser):
    def __init__(self, content):
        super().__init__()
        self.fields, self.rows, self.links, self.ids = {}, [], [], set()
        self.cell = None
        self.feed(content)

    def handle_starttag(self, tag, attributes):
        attrs = dict(attributes)
        if tag == "input" and attrs.get("type") == "hidden":
            self.fields[attrs["name"]] = attrs["value"]
        if tag == "a":
            self.links.append(attrs.get("href"))
        if tag == "tr":
            self.rows.append([])
            if "id" in attrs:
                self.ids.add(attrs["id"])
        if tag == "td":
            self.cell = ""

    def handle_data(self, value):
        if self.cell is not None:
            self.cell += value

    def handle_endtag(self, tag):
        if tag == "td":
            self.rows[-1].append(self.cell)
            self.cell = None


def verify():
    project_dir = Path(__file__).resolve().parent
    passwords = {role: uuid4().hex for role in ("admin", "operator", "auditor")}
    with socket.socket() as first, socket.socket() as second:
        first.bind(("127.0.0.1", 0))
        second.bind(("127.0.0.1", 0))
        port, peer_port = first.getsockname()[1], second.getsockname()[1]
    php = os.getenv("WAREHOUSE_PHP", "php")

    def request(path, role=None, data=None, address=port):
        headers = {}
        if role:
            token = base64.b64encode(f"{role}:{passwords[role]}".encode()).decode()
            headers["Authorization"] = "Basic " + token
        if data is not None:
            headers["Content-Type"] = "application/x-www-form-urlencoded"
        connection = HTTPConnection("127.0.0.1", address, timeout=8)
        try:
            connection.request("GET" if data is None else "POST", path,
                               urlencode(data) if data is not None else None, headers)
            response = connection.getresponse()
            return response.status, response.getheader("Location"), response.read().decode()
        finally:
            connection.close()

    def page(path, role):
        status, _, content = request(path, role)
        assert status == 200, (status, content)
        return Document(content)

    def balances():
        rows = page("/balances?sku=P-01", "auditor").rows
        return {row[1]: int(row[2]) for row in rows if row}

    def history(path="/history?sku=P-01"):
        return [row for row in page(path, "auditor").rows if row]

    def command(kind, qty, source="", target=""):
        return {**page("/operation", "operator").fields, "sku": "P-01",
                "kind": kind, "quantity": qty, "source": source, "target": target}

    def post(data, role="operator", address=port):
        return request("/operation", role, data, address)[:2]

    def launch(address=port):
        process = Popen(
            [php, "-S", f"127.0.0.1:{address}", "-t", "public", "public/index.php"],
            env=env, cwd=project_dir, stdout=DEVNULL, stderr=DEVNULL,
        )
        try:
            for _ in range(80):
                if process.poll() is not None:
                    break
                try:
                    if request("/", address=address)[0] == 401:
                        return process
                except ConnectionError:
                    time.sleep(.1)
        except BaseException:
            process.terminate()
            process.wait()
            raise
        if process.poll() is None:
            process.terminate()
            process.wait()
        raise RuntimeError("Server has not started")

    with tempfile.TemporaryDirectory() as directory:
        env = {**os.environ, "PORT": str(port),
               "WAREHOUSE_DB": str(Path(directory) / "verify.db"),
               **{f"WAREHOUSE_{key.upper()}_PASSWORD": val for key, val in passwords.items()}}
        run([php, "init.php"], env=env, cwd=project_dir, check=True)
        server = launch()
        try:
            for group, code, name in [
                ("products", "P-01", "Подшипник <20>"),
                ("locations", "A-01", "Стеллаж А"),
                ("locations", "B-01", "Стеллаж Б"),
            ]:
                form = page("/catalog", "admin").fields
                payload = {**form, "group": group, "code": code, "name": name}
                assert request("/catalog", "admin", payload)[0] == 303
                assert request("/catalog", "admin", payload)[0] == 409
            assert "Подшипник &lt;20&gt;" in request("/catalog", "admin")[2]
            print("T01 catalog, duplicate and output encoding: OK")
            assert request("/balances")[0] == 401
            receipt = command("receipt", 10, target="A-01")
            assert post(receipt, "auditor")[0] == 403
            assert post({**receipt, "csrf": ""})[0] == 403
            print("T02 credentials, role, form token: OK")
            assert post(receipt) == (303, "/history?sku=P-01&after=0&result=created#movement-1")
            assert balances() == {"A-01": 10}
            print("T03 receipt: OK (A=10)")
            assert post(receipt) == (303, "/history?sku=P-01&after=0&result=replay#movement-1")
            assert post({**receipt, "quantity": 11})[0] == 409
            assert len(history()) == 1 and balances() == {"A-01": 10}
            print("T04 replay and conflicting key: OK")
            assert post(command("transfer", 4, "A-01", "B-01"))[0] == 303
            assert balances() == {"A-01": 6, "B-01": 4}
            print("T05 transfer: OK (A=6, B=4)")
            assert post(command("transfer", 7, "A-01", "B-01"))[0] == 409
            assert balances() == {"A-01": 6, "B-01": 4} and len(history()) == 2
            print("T06 insufficient balance: OK")
            assert post(command("receipt", "1.5", target="A-01"))[0] == 422
            assert post(command("receipt", 1, target="C-01"))[0] == 404
            assert post(command("transfer", 1, "A-01", "A-01"))[0] == 422
            print("T07 invalid values and locations: OK")
            assert post(command("receipt", 999_999_996, target="B-01"))[0] == 303
            assert post(command("transfer", 1, "A-01", "B-01"))[0] == 409
            assert balances() == {"A-01": 6, "B-01": 1_000_000_000}
            assert len(history()) == 3
            print("T08 transaction rollback: OK")
            issues = [command("issue", 5, "A-01") for _ in range(2)]
            peer = launch(peer_port)
            try:
                with ThreadPoolExecutor(max_workers=2) as pool:
                    first_request = pool.submit(post, issues[0], address=port)
                    second_request = pool.submit(post, issues[1], address=peer_port)
                    statuses = sorted([first_request.result()[0], second_request.result()[0]])
            finally:
                peer.terminate()
                peer.wait(8)
            assert statuses == [303, 409] and balances()["A-01"] == 1
            print("T09 concurrent issues: OK (303/409, A=1)")
            for _ in range(22):
                final_receipt = command("receipt", 1, target="A-01")
                status, final_location = post(final_receipt)
                assert status == 303
            links = page("/history?sku=P-01", "auditor").links
            cursor = next(link for link in links if "after=" in link)
            first, second = history(), history(cursor)
            assert len(first) == 25 and len(second) == 1
            assert int(first[-1][0]) < int(second[0][0])
            print("T10 cursor pagination: OK (25 + 1)")
        finally:
            server.terminate()
            server.wait(8)
        server = launch()
        try:
            assert balances() == {"A-01": 23, "B-01": 1_000_000_000}
            assert len(history(cursor)) == 1
            assert post(receipt) == (303, "/history?sku=P-01&after=0&result=replay#movement-1")
            print("T11 persistence after restart: OK")
        finally:
            server.terminate()
            server.wait(8)

        # Seed a separate database so the ordinary workflow is also tested.
        demo_path = Path(directory) / "demo.db"
        demo_env = {**env, "WAREHOUSE_DB": str(demo_path)}
        demo_command = [php, "init.php", "--demo"]
        run(demo_command, env=demo_env, cwd=project_dir, check=True)
        with closing(sqlite3.connect(demo_path)) as db, db:
            assert db.execute("SELECT sku FROM products").fetchall() == [("P-01",)]
            assert db.execute("SELECT code FROM locations ORDER BY code").fetchall() == [
                ("A-01",), ("B-01",)
            ]
            db.execute("UPDATE products SET name = 'Custom name' WHERE sku = 'P-01'")
        run(demo_command, env=demo_env, cwd=project_dir, check=True)
        with closing(sqlite3.connect(demo_path)) as db, db:
            assert db.execute("SELECT name FROM products").fetchall() == [("Custom name",)]
            assert db.execute("SELECT COUNT(*) FROM locations").fetchone() == (2,)
            assert db.execute("SELECT COUNT(*) FROM movements").fetchone() == (0,)
        print("T12 repeatable demo setup: OK")

        # Create 51 balances for a separate item to exercise the page boundaries.
        with closing(sqlite3.connect(env["WAREHOUSE_DB"])) as db, db:
            db.execute("PRAGMA foreign_keys=ON")
            db.execute("INSERT INTO products VALUES ('P-02', 'Test item')")
            addresses = [f"TEST-{index:02}" for index in range(51)]
            db.executemany("INSERT INTO locations VALUES (?, ?)", [(code, code) for code in addresses])
            db.executemany("INSERT INTO balances VALUES ('P-02', ?, 1)", [(code,) for code in addresses])

        server = launch()
        try:
            path = "/balances?sku=P-02"
            visited = []
            for expected_offset in (0, 25, 50):
                doc = page(path, "auditor")
                rows = [row for row in doc.rows if row]
                assert all(row[0] == "P-02" for row in rows)
                assert len(rows) == (1 if expected_offset == 50 else 25)
                visited.extend(row[1] for row in rows)
                links = [url for url in doc.links if url.startswith("/balances?")]
                offsets = [parse_qs(urlsplit(url).query)["offset"][0] for url in links]
                if expected_offset == 0:
                    assert offsets == ["25"]
                elif expected_offset == 25:
                    assert offsets == ["0", "50"]
                    assert [row[1] for row in page(links[0], "auditor").rows if row] == addresses[:25]
                else:
                    assert offsets == ["25"]
                    break
                path = links[-1]
            assert visited == addresses
            assert request("/balances?sku=P-02&offset=-1", "auditor")[0] == 422
            print("T13 balance pagination and preserved filter: OK (25 + 25 + 1)")

            destination = urlsplit(final_location)
            assert parse_qs(destination.query) == {
                "sku": ["P-01"], "after": ["25"], "result": ["created"]
            }
            assert destination.fragment == "movement-26"
            doc = page(destination.path + "?" + destination.query, "auditor")
            assert destination.fragment in doc.ids
            assert [row[0] for row in doc.rows if row] == ["26"]
            replay_status, replay_location = post(final_receipt)
            assert replay_status == 303
            assert replay_location == final_location.replace("result=created", "result=replay")
            assert [row[0] for row in history(cursor)] == ["26"]
            print("T14 redirect to saved movement and replay: OK (movement 26)")
        finally:
            server.terminate()
            server.wait(8)


if __name__ == "__main__":
    verify()
