import argparse
import json
import os
from typing import List, Optional

from .service import GoogleDriveService


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog="open-gdrive",
        description="CLI for Google Drive operations via open-google-drive-uploader.",
    )
    parser.add_argument(
        "--credentials",
        default=os.environ.get("GDRIVE_CREDENTIALS_PATH", "credentials.json"),
        help="Path to OAuth2 client secrets or service account JSON (default: GDRIVE_CREDENTIALS_PATH or credentials.json).",
    )
    parser.add_argument(
        "--token",
        default=os.environ.get("GDRIVE_TOKEN_PATH"),
        help="Path to OAuth2 token JSON (default: GDRIVE_TOKEN_PATH).",
    )

    subparsers = parser.add_subparsers(dest="command", required=True)

    subparsers.add_parser("quota", help="Show Google Drive storage quota.")

    search_p = subparsers.add_parser("search", help="Search files on Google Drive.")
    search_p.add_argument("query", help="Filename substring or Drive query string.")
    search_p.add_argument("--page-size", type=int, default=20, help="Maximum results to return.")

    upload_p = subparsers.add_parser("upload", help="Upload a local file to a Drive folder.")
    upload_p.add_argument("file", help="Local file path to upload.")
    upload_p.add_argument("folder", help="Target Drive folder path (e.g. 'App/Uploads').")
    upload_p.add_argument("--private", action="store_true", help="Do not set public reader permissions.")
    upload_p.add_argument("--deduplicate", action="store_true", help="Skip upload if matching MD5 exists.")

    sync_p = subparsers.add_parser("sync", help="Recursively sync a local directory to Google Drive.")
    sync_p.add_argument("local_dir", help="Local directory path.")
    sync_p.add_argument("remote_folder", help="Remote Drive folder path.")
    sync_p.add_argument("--prune", action="store_true", help="Delete local files after MD5-verified upload.")

    subparsers.add_parser("doctor", help="Run diagnostics and health checks.")

    return parser


def main(argv: Optional[List[str]] = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)
    svc = GoogleDriveService(args.credentials, token_path=args.token)

    if args.command == "quota":
        result = svc.get_storage_quota()
        print(json.dumps(result, indent=2))
        return 0

    if args.command == "search":
        result = svc.search_files(args.query, page_size=args.page_size)
        print(json.dumps(result, indent=2))
        return 0

    if args.command == "upload":
        result = svc.upload_file(
            args.file,
            args.folder,
            make_public=not args.private,
            deduplicate=args.deduplicate,
        )
        print(json.dumps(result, indent=2))
        return 0

    if args.command == "sync":
        result = svc.sync_directory(
            args.local_dir,
            args.remote_folder,
            prune_verified=args.prune,
        )
        print(json.dumps(result, indent=2))
        return 1 if result.get("failed") else 0

    if args.command == "doctor":
        result = svc.check_health()
        print(json.dumps(result, indent=2))
        return 0 if result.get("drive_connected") and not result.get("errors") else 1

    parser.print_help()
    return 1


if __name__ == "__main__":
    raise SystemExit(main())
