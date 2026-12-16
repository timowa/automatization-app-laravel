"""One read-only HTTP request per restricted SSH session, with fixed local destinations."""
import http.client
import os
import re
import shutil
import signal
import sys
from http.server import BaseHTTPRequestHandler

PORTS = {"node": 19100, "cadvisor": 18080, "loki": 13100}
LOKI_READ = re.compile(
    r"/ready|/loki/api/v1/(?:query|query_range|series|labels?|label/[a-zA-Z0-9_]+/values"
    r"|status/buildinfo|index/(?:stats|volume|volume_range)|detected_fields|detected_labels"
    r"|detected_field/[a-zA-Z0-9_]+/values|patterns)"
)


class Request(BaseHTTPRequestHandler):
    def __init__(self, source):
        self.source = source
        self.rfile, self.wfile = sys.stdin.buffer, sys.stdout.buffer
        self.handle_one_request()

    def log_message(self, *args):
        # Do not record user queries.
        pass

    def do_GET(self):
        path = self.path.partition("?")[0]
        if self.source == "loki":
            if not LOKI_READ.fullmatch(path):
                return self.send_error(403)
        elif self.path != "/metrics" or self.command != "GET":
            return self.send_error(403)

        length = self.headers.get("Content-Length", "0")
        if "Transfer-Encoding" in self.headers or not re.fullmatch(r"[0-9]{1,7}", length):
            return self.send_error(400)
        size = int(length)
        if size > 1048576 or (self.command == "GET" and size):
            return self.send_error(413)
        if self.command == "POST" and self.headers.get_content_type() != "application/x-www-form-urlencoded":
            return self.send_error(415)

        body = self.rfile.read(size)
        if len(body) != size:
            return self.send_error(400)
        headers = {"Content-Type": "application/x-www-form-urlencoded"} if self.command == "POST" else {}
        upstream = http.client.HTTPConnection("127.0.0.1", PORTS[self.source], timeout=30)
        try:
            upstream.request(self.command, self.path, body or None, headers)
            response = upstream.getresponse()
        except (OSError, ValueError, http.client.HTTPException):
            return self.send_error(502)

        with response:
            self.send_response_only(response.status)
            self.send_header("Content-Type", response.getheader("Content-Type", "application/octet-stream"))
            self.send_header("Connection", "close")
            self.end_headers()
            shutil.copyfileobj(response, self.wfile)

    do_POST = do_GET


if __name__ == "__main__":
    source = os.environ.get("SSH_ORIGINAL_COMMAND", "")
    if source not in PORTS:
        sys.exit(126)
    signal.alarm(60)
    Request(source)
