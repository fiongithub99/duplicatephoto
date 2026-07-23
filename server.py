from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from email.message import EmailMessage
import hashlib
import json
import os
import re
import secrets
import smtplib
from pathlib import Path
from urllib.parse import parse_qs, unquote, urlparse


ROOT = Path(__file__).resolve().parent
UPLOAD_DIR = ROOT / "uploads"
OUTBOX_DIR = ROOT / "outbox"
USERS_FILE = ROOT / "users.json"
HOST = os.environ.get("HOST", "0.0.0.0")
PORT = int(os.environ.get("PORT", "8082"))
RESET_TOKENS = {}


def hash_password(password, salt=None):
    salt = salt or secrets.token_hex(16)
    password_hash = hashlib.pbkdf2_hmac("sha256", password.encode("utf-8"), salt.encode("utf-8"), 120000)
    return {"salt": salt, "hash": password_hash.hex()}


def verify_password(password, stored):
    candidate = hash_password(password, stored["salt"])
    return secrets.compare_digest(candidate["hash"], stored["hash"])


def load_users():
    ensure_users_file()
    return json.loads(USERS_FILE.read_text(encoding="utf-8"))


def save_users(users):
    USERS_FILE.write_text(json.dumps(users, indent=2), encoding="utf-8")


def ensure_users_file():
    if USERS_FILE.exists():
        return

    default_password = hash_password("Password123")
    USERS_FILE.write_text(
        json.dumps(
            {
                "users": [
                    {
                        "email": "user@example.com",
                        "name": "Demo User",
                        "password": default_password,
                    }
                ]
            },
            indent=2,
        ),
        encoding="utf-8",
    )


def json_response(handler, status, payload):
    data = json.dumps(payload).encode("utf-8")
    handler.send_response(status)
    handler.send_header("Content-Type", "application/json")
    handler.send_header("Content-Length", str(len(data)))
    handler.end_headers()
    handler.wfile.write(data)


def read_json(handler):
    content_length = int(handler.headers.get("Content-Length", "0"))
    body = handler.rfile.read(content_length)
    if not body:
        return {}
    return json.loads(body.decode("utf-8"))


def clean_filename(filename):
    name = Path(unquote(filename)).name.strip()
    name = re.sub(r"[^A-Za-z0-9._ -]", "_", name)
    return name or "upload.bin"


def unique_path(filename):
    UPLOAD_DIR.mkdir(exist_ok=True)
    base_path = UPLOAD_DIR / clean_filename(filename)

    if not base_path.exists():
        return base_path

    stem = base_path.stem
    suffix = base_path.suffix
    index = 1
    while True:
        candidate = UPLOAD_DIR / f"{stem}-{index}{suffix}"
        if not candidate.exists():
            return candidate
        index += 1


def find_user(email):
    email = email.strip().lower()
    users = load_users()
    for user in users["users"]:
        if user["email"].lower() == email:
            return users, user
    return users, None


def send_reset_email(email, reset_link):
    OUTBOX_DIR.mkdir(exist_ok=True)
    sender = os.environ.get("MAIL_FROM", "no-reply@local-upload.test")
    message = EmailMessage()
    message["From"] = sender
    message["To"] = email
    message["Subject"] = "Reset your Upload Center password"
    message.set_content(
        "Use this link to reset your password:\n\n"
        f"{reset_link}\n\n"
        "If you did not request this, you can ignore this email.\n"
    )

    outbox_file = OUTBOX_DIR / f"reset-{secrets.token_hex(6)}.eml"
    outbox_file.write_text(
        f"From: {sender}\n"
        f"To: {email}\n"
        "Subject: Reset your Upload Center password\n\n"
        "Use this link to reset your password:\n\n"
        f"{reset_link}\n\n"
        "If you did not request this, you can ignore this email.\n",
        encoding="utf-8",
    )

    smtp_host = os.environ.get("SMTP_HOST")
    if smtp_host:
        smtp_port = int(os.environ.get("SMTP_PORT", "587"))
        smtp_user = os.environ.get("SMTP_USER")
        smtp_password = os.environ.get("SMTP_PASSWORD")

        with smtplib.SMTP(smtp_host, smtp_port) as smtp:
            smtp.starttls()
            if smtp_user and smtp_password:
                smtp.login(smtp_user, smtp_password)
            smtp.send_message(message)

    return outbox_file.name


def parse_multipart(body, content_type):
    match = re.search(r"boundary=(?P<boundary>[^;]+)", content_type)
    if not match:
        return []

    boundary = match.group("boundary").strip('"').encode()
    files = []

    for part in body.split(b"--" + boundary):
        part = part.strip()
        if not part or part == b"--":
            continue

        header_blob, _, file_bytes = part.partition(b"\r\n\r\n")
        if not file_bytes:
            continue

        headers = header_blob.decode("utf-8", errors="ignore")
        disposition = re.search(r'Content-Disposition:.*filename="(?P<filename>[^"]*)"', headers)
        if not disposition:
            continue

        filename = disposition.group("filename")
        if not filename:
            continue

        if file_bytes.endswith(b"\r\n"):
            file_bytes = file_bytes[:-2]

        files.append((filename, file_bytes))

    return files


class UploadHandler(SimpleHTTPRequestHandler):
    def __init__(self, *args, **kwargs):
        super().__init__(*args, directory=str(ROOT), **kwargs)

    def do_POST(self):
        parsed_path = urlparse(self.path)

        if parsed_path.path == "/api/login":
            data = read_json(self)
            email = data.get("email", "")
            password = data.get("password", "")
            _, user = find_user(email)

            if not user or not verify_password(password, user["password"]):
                json_response(self, 401, {"message": "Invalid email or password."})
                return

            json_response(self, 200, {"email": user["email"], "name": user["name"]})
            return

        if parsed_path.path == "/api/request-reset":
            data = read_json(self)
            email = data.get("email", "")
            _, user = find_user(email)

            if user:
                token = secrets.token_urlsafe(32)
                RESET_TOKENS[token] = user["email"]
                public_url = os.environ.get("RAILWAY_PUBLIC_DOMAIN")
                reset_base_url = f"https://{public_url}" if public_url else f"http://localhost:{PORT}"
                reset_link = f"{reset_base_url}/new-password.html?token={token}"
                outbox_file = send_reset_email(user["email"], reset_link)
                print(f"Password reset email for {user['email']} saved to outbox/{outbox_file}")

            json_response(self, 200, {"message": "If that email exists, a reset link has been sent."})
            return

        if parsed_path.path == "/api/reset-password":
            data = read_json(self)
            token = data.get("token", "")
            password = data.get("password", "")
            email = RESET_TOKENS.get(token)

            if not email:
                json_response(self, 400, {"message": "Reset link is invalid or expired."})
                return

            if len(password) < 8:
                json_response(self, 400, {"message": "Password must be at least 8 characters."})
                return

            users, user = find_user(email)
            user["password"] = hash_password(password)
            save_users(users)
            RESET_TOKENS.pop(token, None)
            json_response(self, 200, {"message": "Password has been reset."})
            return

        if parsed_path.path != "/upload":
            self.send_error(404, "Not found")
            return

        content_type = self.headers.get("Content-Type", "")
        content_length = int(self.headers.get("Content-Length", "0"))
        body = self.rfile.read(content_length)
        files = parse_multipart(body, content_type)
        saved_files = []

        for filename, file_bytes in files:
            target = unique_path(filename)
            target.write_bytes(file_bytes)
            saved_files.append({"originalName": filename, "savedName": target.name, "size": len(file_bytes)})

        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(json.dumps({"files": saved_files}).encode("utf-8"))


if __name__ == "__main__":
    UPLOAD_DIR.mkdir(exist_ok=True)
    OUTBOX_DIR.mkdir(exist_ok=True)
    ensure_users_file()
    server = ThreadingHTTPServer((HOST, PORT), UploadHandler)
    print(f"Serving on http://{HOST}:{PORT}")
    print(f"Saving uploads to {UPLOAD_DIR}")
    print(f"Writing reset emails to {OUTBOX_DIR}")
    server.serve_forever()
