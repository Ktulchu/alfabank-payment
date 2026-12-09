"""Synthetic, stateless REST fixture bound to loopback."""
import argparse
import datetime as dt
import json
from http.server import BaseHTTPRequestHandler, HTTPServer
from urllib.parse import parse_qs

ORDERS = {
    "SYNTH-PAID": (2, 0, "0ad28b30-5b26-469a-97ec-dddd91fde0a1"),
    "SYNTH-EXPIRED": (6, -2007, "0ad28b30-5b26-469a-97ec-dddd91fde0a2"),
    "SYNTH-NO-ID": (0, -100, None),
}
REPORT_DATE = dt.datetime(2025, 6, 12, 12, 0, 0)


def status(number):
    if number not in ORDERS:
        return {"errorCode": "6"}
    order_status, action_code, bank_id = ORDERS[number]
    result = {"errorCode": "0", "orderNumber": number, "orderStatus": order_status,
              "actionCode": action_code, "currency": "810", "amount": 100}
    if bank_id:
        result["attributes"] = [{"name": "mdOrder", "value": bank_id}]
    if order_status == 2:
        result["paymentAmountInfo"] = {"depositedAmount": 100}
    return result


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass

    def send_json(self, code, payload):
        body = json.dumps(payload).encode("ascii")
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_POST(self):
        if self.path not in {"/getOrderStatusExtended.do", "/getLastOrdersForMerchants.do"}:
            self.send_json(404, {"errorCode": 5})
            return
        try:
            length = int(self.headers.get("Content-Length", 0))
            if not 0 < length <= 4096:
                raise ValueError
            fields = parse_qs(self.rfile.read(length).decode("ascii"),
                              strict_parsing=True, max_num_fields=16)
            if any(len(values) != 1 for values in fields.values()):
                raise ValueError
            fields = {name: values[0] for name, values in fields.items()}
        except ValueError:
            self.send_json(400, {"errorCode": 5})
            return
        if (fields.get("userName"), fields.get("password")) != ("synthetic-api", "synthetic-only"):
            self.send_json(200, {"errorCode": 5})
            return
        if self.path == "/getOrderStatusExtended.do":
            self.send_json(200, status(fields.get("orderNumber")))
        else:
            self.send_json(200, self.report(fields))

    def report(self, fields):
        if self.server.deny_report or fields.get("merchants") != "synthetic-merchant":
            return {"errorCode": "10"}
        try:
            start, end = [dt.datetime.strptime(fields[key], "%Y%m%d%H%M%S")
                          for key in ("from", "to")]
            size = int(fields["size"])
            if fields.get("page") != "0" or not 1 <= size <= 200 or not start < end:
                raise ValueError
        except (KeyError, ValueError):
            return {"errorCode": "5"}
        entries = []
        if start <= REPORT_DATE < end and fields.get("transactionStates") == "DEPOSITED":
            entries = [status("SYNTH-PAID")]
        return {"errorCode": "0", "orderStatuses": entries, "totalCount": len(entries),
                "page": 0, "pageSize": size}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--deny-report", action="store_true")
    args = parser.parse_args()
    with HTTPServer(("127.0.0.1", 18742), Handler) as server:
        server.deny_report = args.deny_report
        server.serve_forever()


if __name__ == "__main__":
    main()
