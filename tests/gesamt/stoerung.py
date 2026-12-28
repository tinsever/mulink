#!/usr/bin/env python3
"""Leitung zwischen den Staaten, die sich auf Wunsch schlecht benimmt.

Alle Server sprechen über dieses Programm miteinander. Es reicht Anfragen unverändert weiter und schneidet die
Nachrichten mit. Der Prüfablauf stellt über Port 8080 Störungen ein, je Zielstaat:

  gut       weiterreichen
  weg       Verbindung sofort trennen, der Staat ist nicht erreichbar
  verloren  zustellen, dann die Antwort unterschlagen
  doppelt   jede Nachricht zweimal zugleich zustellen

Ziele sind Paare wie sta-a.test=172.18.0.5. Für Programme ohne eigenes HTTPS ist die Leitung zugleich der Webserver
davor. Dann steht am Ziel ein Port: node.test=node:8171.
"""
import http.client
import json
import socket
import ssl
import sys
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

targets = dict(pair.split("=", 1) for pair in sys.argv[1:])
modes, seen, counts, lock = {}, [], {}, threading.Lock()
trust = ssl.create_default_context(cafile="/srv/ca/ca.crt")


def forward(host, method, path, headers, body):
    address, _, port = targets[host].partition(":")
    raw = socket.create_connection((address, int(port or 443)), timeout=60)
    connection = http.client.HTTPSConnection(host, timeout=60, context=trust)
    connection.sock = raw if port else trust.wrap_socket(raw, server_hostname=host)
    connection.putrequest(method, path, skip_host=True, skip_accept_encoding=True)
    for name, value in headers.items():
        if name.lower() not in ("connection", "transfer-encoding", "content-length"):
            connection.putheader(name, value)
    if body or method == "POST":
        connection.putheader("Content-Length", str(len(body)))
    connection.putheader("Connection", "close")
    connection.endheaders(body)
    response = connection.getresponse()
    result = response.status, response.getheaders(), response.read()
    connection.close()
    return result


class Line(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def handle_any(self):
        body = self.rfile.read(int(self.headers.get("Content-Length") or 0))
        host = (self.headers.get("Host") or "").split(":")[0]
        self.close_connection = True
        with lock:
            rule = modes.get(host) or {"mode": "gut"}
            mode = rule["mode"]
            if rule.get("count") is not None and mode != "gut" and (mode == "weg" or self.command == "POST"):
                rule["count"] -= 1
                if rule["count"] <= 0:
                    modes.pop(host, None)
            counts[f"{host} {mode}"] = counts.get(f"{host} {mode}", 0) + 1
        if host not in targets or mode == "weg":
            return self.cut()
        if self.command == "POST":
            with lock:
                seen.append({"host": host, "path": self.path, "type": self.headers.get("Content-Type", ""), "body": body.decode("utf-8", "replace")})
        call = (host, self.command, self.path, self.headers, body)
        try:
            if mode == "doppelt" and self.command == "POST":
                second = threading.Thread(target=forward, args=call)
                second.start()
                status, headers, content = forward(*call)
                second.join()
            else:
                status, headers, content = forward(*call)
        except OSError as error:
            print("Ziel antwortet nicht:", host, error, flush=True)
            return self.cut()
        if mode == "verloren" and self.command == "POST":
            return self.cut()
        self.send_response_only(status)
        for name, value in headers:
            if name.lower() not in ("connection", "transfer-encoding", "content-length", "keep-alive"):
                self.send_header(name, value)
        self.send_header("Content-Length", str(len(content)))
        self.send_header("Connection", "close")
        self.end_headers()
        if self.command != "HEAD":
            self.wfile.write(content)

    do_GET = do_POST = do_HEAD = do_PUT = do_DELETE = do_OPTIONS = handle_any

    def cut(self):
        try:
            self.connection.shutdown(socket.SHUT_RDWR)
        except OSError:
            pass

    def log_message(self, *arguments):
        pass


class Control(BaseHTTPRequestHandler):
    def reply(self, data):
        content = json.dumps(data).encode()
        self.send_response(200)
        self.send_header("Content-Length", str(len(content)))
        self.end_headers()
        self.wfile.write(content)

    def do_POST(self):
        wanted = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        with lock:
            modes.clear()
            modes.update(wanted)
        self.reply({})

    def do_GET(self):
        with lock:
            self.reply({"seen": seen, "counts": counts} if self.path == "/mitschnitt" else counts)

    def log_message(self, *arguments):
        pass


class Server(ThreadingHTTPServer):
    daemon_threads = True
    request_queue_size = 128

    def handle_error(self, request, client_address):
        pass


line = Server(("", 443), Line)
own = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
own.load_cert_chain("/srv/ca/site.crt", "/srv/ca/site.key")
line.socket = own.wrap_socket(line.socket, server_side=True, do_handshake_on_connect=False)
threading.Thread(target=line.serve_forever, daemon=True).start()
Server(("", 8080), Control).serve_forever()
