#!/usr/bin/env python3
"""
MedScan serial bridge: PHP kiosk -> Arduino 5-medicine dispenser (PCA9685).

The kiosk command gives a channel (1..5) and a quantity. The bridge sends one
"D<channel>" line per tablet, because the firmware releases one unit per line:

    bridge -> Arduino : D3
    Arduino -> bridge : DONE CH3              (the hatch opened)
                        DISPENSE FAIL CH3     + ERROR <reason>
                        ERROR USE D1-D5

The bridge then reports "ok" or "jam" back to the PHP kiosk.

Run it on the kiosk PC while the PHP server is running:
    python kiosk/hardware/serial_bridge.py --port COM3
"""
import argparse
import json
import time
import urllib.error
import urllib.request

import serial

# A single unit takes about 1.3 s (open, rest, close) plus the delay calls.
UNIT_TIMEOUT_S = 15
BOOT_TIMEOUT_S = 6


def http_json(url, payload=None, timeout=10):
    data = None
    headers = {}
    if payload is not None:
        data = json.dumps(payload).encode("utf-8")
        headers["Content-Type"] = "application/json"
    request = urllib.request.Request(url, data=data, headers=headers)
    with urllib.request.urlopen(request, timeout=timeout) as response:
        body = response.read().decode("utf-8")
    return json.loads(body) if body else None


def read_line(board, timeout):
    """Read one line from the board, or None when nothing arrives in time."""
    board.timeout = timeout
    raw = board.readline().decode("ascii", "ignore").strip()
    if not raw:
        return None
    print(f"Arduino: {raw}")
    return raw


def wait_for(board, prefixes, timeout):
    """Wait for a line that starts with one of the prefixes."""
    deadline = time.time() + timeout
    while time.time() < deadline:
        line = read_line(board, 2)
        if line is None:
            continue
        for prefix in prefixes:
            if line.startswith(prefix):
                return line
    return None


def boot_check(board):
    """Read the boot banner and probe the servo driver once."""
    time.sleep(2)  # The Uno resets when the port opens.

    ready = wait_for(board, ("READY", "NOTREADY"), BOOT_TIMEOUT_S)
    if ready is None:
        print("No boot message from the Arduino. Check the port and the baud rate.")

    board.write(b"SELFTEST\n")
    board.flush()
    result = wait_for(board, ("SELFTEST",), BOOT_TIMEOUT_S)
    if result is None:
        print("The Arduino did not answer SELFTEST.")
    elif result.startswith("SELFTEST OK"):
        print("Servo driver (PCA9685) found. Ready to dispense.")
    else:
        print("WARNING: " + result + " - check SDA/SCL, 5V and the shared GND.")
        print("Every dispense will fail until the servo driver answers.")


def dispense_unit(board, channel):
    """Release one unit. Returns (ok, detail)."""
    line = f"D{channel}\n"
    print(f"Sending {line.strip()}")
    board.write(line.encode("ascii"))
    board.flush()

    deadline = time.time() + UNIT_TIMEOUT_S
    while time.time() < deadline:
        reply = read_line(board, 2)
        if reply is None:
            continue
        if reply.startswith("DONE CH"):
            return True, reply
        if reply.startswith("DISPENSE FAIL"):
            # The firmware follows with a separate "ERROR <reason>" line.
            reason = wait_for(board, ("ERROR",), 2)
            return False, reason or reply
        if reply.startswith("ERROR"):
            return False, reply
        # Ignore chatter such as WARN lines and keep waiting.
    return False, "No answer from the Arduino."


def main():
    parser = argparse.ArgumentParser(description="MedScan Arduino serial bridge")
    parser.add_argument("--port", required=True, help="Serial port, e.g. COM3 or /dev/ttyACM0")
    parser.add_argument("--baud", type=int, default=9600)
    parser.add_argument("--base", default="http://127.0.0.1:8000", help="Kiosk base URL")
    parser.add_argument("--token", default="medscan-demo-token", help="Shared Arduino token")
    args = parser.parse_args()

    base = args.base.rstrip("/")
    next_url = f"{base}/api/arduino/next.php?token={args.token}"
    ack_url = f"{base}/api/arduino/ack.php"

    try:
        board = serial.Serial(args.port, args.baud, timeout=1)
    except serial.SerialException as error:
        print(f"Cannot open {args.port}: {error}")
        print("Close the Arduino Serial Monitor first, then try again.")
        return

    print(f"Bridge ready on {args.port}. Waiting for kiosk commands...")

    try:
        boot_check(board)

        while True:
            try:
                command = http_json(next_url)
            except urllib.error.HTTPError as error:
                if error.code == 204:
                    time.sleep(0.5)
                    continue
                print(f"Kiosk error: {error.code}")
                time.sleep(2)
                continue
            except Exception as error:
                print(f"Kiosk not reachable: {error}")
                time.sleep(2)
                continue

            if not command:
                time.sleep(0.5)
                continue

            try:
                channel = int(command["slot"])
                qty = int(command["qty"])
            except (KeyError, TypeError, ValueError):
                print(f"Bad command from the kiosk: {command}")
                http_json(ack_url, {"id": command.get("id"), "result": "jam", "sensor_count": 0,
                                    "detail": "Bad command from the kiosk.", "token": args.token})
                continue

            if channel < 1 or channel > 5 or qty < 1 or qty > 20:
                print(f"Channel {channel} / qty {qty} is out of range.")
                http_json(ack_url, {"id": command["id"], "result": "jam", "sensor_count": 0,
                                    "detail": f"Channel {channel} / qty {qty} is out of range.",
                                    "token": args.token})
                continue

            released = 0
            ok = True
            detail = ""

            for unit in range(qty):
                print(f"Unit {unit + 1} of {qty} from channel {channel}")
                ok, detail = dispense_unit(board, channel)
                if not ok:
                    break
                released += 1

            if ok:
                # One order-complete tone for the whole order.
                board.write(b"BUZZ\n")
                board.flush()
                wait_for(board, ("DONE BUZZ",), 4)
                detail = f"Channel {channel} confirmed {released} unit(s)."
            else:
                detail = f"Channel {channel} released {released} of {qty}. {detail}"

            print(detail)
            try:
                http_json(ack_url, {
                    "id": command["id"],
                    "result": "ok" if ok else "jam",
                    "sensor_count": released,
                    "detail": detail,
                    "token": args.token,
                })
                print("Reported the result to the kiosk.")
            except Exception as error:
                print(f"Could not report the result: {error}")
    except KeyboardInterrupt:
        print("\nBridge stopped.")
    finally:
        board.close()


if __name__ == "__main__":
    main()
