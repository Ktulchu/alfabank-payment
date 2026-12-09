"""Run the stage 7.2 fixtures with TLS for the PHP integration check."""
import pathlib
import ssl
import sys

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parents[2]))
from probe_stub import Handler, HTTPServer

with HTTPServer(("127.0.0.1", 18742), Handler) as server:
    server.deny_report = False
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(sys.argv[1], sys.argv[2])
    server.socket = context.wrap_socket(server.socket, server_side=True)
    server.serve_forever()
