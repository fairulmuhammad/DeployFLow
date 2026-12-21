#!/usr/bin/env python3
"""DeployFlow demo app (DF-034 chunk 3): zero-dependency stdlib server.

- GET /         -> hello page
- GET /healthz  -> 200 "ok", or 500 when BROKEN=1 (the broken-commit
  scenario for staging smoke: set BROKEN=1 as a DeployFlow env var,
  deploy, watch HEALTH_CHECK_FAILED with the previous release active).
"""

import os
from http.server import BaseHTTPRequestHandler, HTTPServer

BROKEN = os.environ.get("BROKEN") == "1"
PORT = int(os.environ.get("PORT", "8080"))

INDEX = b"""<!doctype html>
<html><head><title>DeployFlow Demo</title></head>
<body><h1>DeployFlow Demo</h1><p>It works - deployed by DeployFlow.</p></body></html>
"""


class Handler(BaseHTTPRequestHandler):
    def do_GET(self):
        if self.path == "/healthz":
            body = b"broken" if BROKEN else b"ok"
            self.send_response(500 if BROKEN else 200)
        elif self.path == "/":
            body = INDEX
            self.send_response(200)
        else:
            body = b"not found"
            self.send_response(404)
        self.send_header("Content-Type", "text/html; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *args):
        pass


if __name__ == "__main__":
    HTTPServer(("0.0.0.0", PORT), Handler).serve_forever()
