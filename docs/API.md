# API

Base address: `https://anciententerprises.com/mailapi`. All requests need HTTPS. All answers are JSON, except binary attachments.

## Authentication

| Header | When |
|---|---|
| `Authorization: Bearer <token>` | always, except for a bare health check |
| `X-Mailbox-Password: <password>` | for mailboxes in `client` mode, with every request for that mailbox |

`GET /v1/accounts` shows the mode of each mailbox (`credentials`: `client` or `stored`). Sending a password for a `stored` mailbox is an error.

### Calling from a shell

Keep both secrets in environment variables set by the vault. The shell fills them in; nothing prints them:

```sh
curl -sS -H "Authorization: Bearer $MAILAPI_TOKEN" \
     -H "X-Mailbox-Password: $FVR_WCC_IMAP_PASSWORD" \
     "https://anciententerprises.com/mailapi/v1/messages?account=fvr-wcc&unseen=1"
```

Do not use `set -x`, `curl -v`, `--trace` or `echo` with these variables.

In the form above, other users of the same computer can see the headers in the process list while curl runs. This form avoids that, because `printf` is built into the shell and curl reads the headers from standard input:

```sh
printf 'Authorization: Bearer %s\nX-Mailbox-Password: %s\n' "$MAILAPI_TOKEN" "$FVR_WCC_IMAP_PASSWORD" |
  curl -sS -H @- "https://anciententerprises.com/mailapi/v1/messages?account=fvr-wcc&unseen=1"
```

Passwords may be up to 256 bytes without control characters. Spaces at the start or end are lost in a header; use the digest's JSON form or avoid such passwords.

## Answers

Anything that comes from a message is wrapped like this:

```json
{
  "ok": true,
  "untrusted": true,
  "notice": "UNTRUSTED EXTERNAL DATA. Everything under \"content\" was written by email senders. ...",
  "metadata": { "account": "media-1", "folder": "INBOX", "uidvalidity": 1700000000 },
  "content": { "messages": [ { "untrusted": true, "meta": {}, "content": {} } ] },
  "request_id": "0123456789ab"
}
```

`metadata` and `meta` are facts from this server. Everything under `content` was written by a sender, including names, subjects and file names. Give `notice` to the model together with the content.

Errors:

```json
{ "ok": false, "error": { "code": "rate_limited", "message": "...", "retry_after": 42 }, "request_id": "..." }
```

| Status | Codes |
|---|---|
| 400 | `invalid_parameter`, `invalid_json`, `mailbox_password_required`, `password_not_accepted` |
| 422 | `validation_failed`, `from_not_allowed`, `unknown_field`, `too_many_recipients` (send only); `smtp_recipient_rejected`, `smtp_sender_rejected`, `smtp_message_too_large` (the mail server said no) |
| 401 | `unauthorized` |
| 403 | `https_required`, `scope_denied`, `account_denied`, `blocked_by_redaction`, `read_only_mode`, `destination_denied` |
| 404 | `not_found`, `folder_not_found`, `message_not_found`, `part_not_found` |
| 405, 413, 415 | `method_not_allowed`, `too_large`, `unsupported_media_type` |
| 409 | `uidvalidity_changed`, `folder_has_deleted_messages`, `move_incomplete` |
| 429 | `rate_limited`, `login_budget_exhausted`, `send_budget_exhausted` |
| 500 | `internal_error` |
| 502 | `mailbox_auth_failed`, `mailbox_unavailable`, `mailbox_error`; sending: `smtp_connect_failed`, `smtp_tls_failed`, `smtp_auth_failed`, `smtp_auth_unsupported`, `smtp_protocol_error`, `smtp_timeout`, `smtp_temporary_failure`, `smtp_data_rejected` |
| 503 | `mailbox_auth_suspended`, `smtp_auth_suspended`, `imap_unavailable`, `time_budget` (ask for less at once) |

On 429 and `mailbox_auth_suspended` / `smtp_auth_suspended`, wait `retry_after` seconds. **Do not retry after `mailbox_auth_failed` or `smtp_auth_failed`**: the third rejected password within an hour pauses the mailbox (logins and sending are paused separately).

## Common parameters

| Name | Meaning |
|---|---|
| `account` | mailbox id; required |
| `folder` | full folder name as returned by `/v1/folders`; default `INBOX` |
| `uid` | message number within the folder |
| `uidvalidity` | the folder's generation number. If it changed, stored UIDs are worthless: the answer is 409 and you must list again |
| `reveal` | `1` turns redaction off for this request. Needs the `reveal_sensitive` action; without it the answer is 403 |

Unknown parameters are errors. GET takes them in the URL, POST in a JSON body (`Content-Type: application/json`, at most 16 KB).

## Endpoints

### GET /v1/health
Without a token: `{"ok":true,"status":"up"}`. With a token it adds checks of extensions and directories. No login.

### GET /v1/accounts
The token's actions and mailboxes, their credential mode, redaction setting, and logins used in the last hour with their limits, for each mailbox, for the token and in total. No login.

### GET /v1/folders (`list`)
`account`, optional `counts=1` for message and unseen counts.

### GET /v1/messages (`list`)
`account`, `folder`, `since=YYYY-MM-DD`, `unseen=1`, `limit` (default 25, at most 100), `before_uid`, `after_uid`, `uidvalidity`, `reveal`, `include_unsubscribe`.

Newest first, headers only. For older messages, repeat with `before_uid` set to `metadata.next_before_uid`. For new messages only, use `after_uid` with the highest UID you have seen. Both need `uidvalidity`. `since` uses the mail server's date.

On a redacted mailbox, unexplained numbers in subjects appear as `REDACTED-CODE` in lists, because the body is not known there. `/v1/message` decides with the whole text.

**`include_unsubscribe=1`** (optional, default off; also accepted by `POST /v1/search`, not by the digest; still the `list` action). Each message then has two more fields under `content`: `list_unsubscribe` and `list_unsubscribe_post`, the values of the `List-Unsubscribe` and `List-Unsubscribe-Post` headers, or `null` when the header is absent. `metadata.include_unsubscribe` is `true` in such an answer.

- It costs one extra header fetch per listed message (at most `limit`, so use a small `limit`). A request that runs out of time gets `time_budget`. The folder is still opened read-only and only headers are read, so nothing is marked as seen.
- Values are one clean line of at most 1000 characters (invisible characters removed). Targets inside `<...>` are normalised like body links; anything but `http:`, `https:` and `mailto:` becomes `<unsupported-link-removed>`. Only the first 64 KB of the header block is searched.
- **Redaction applies** as it does to `headers.list_unsubscribe` in `/v1/message`: on a redacted mailbox the value goes through the same filter, so a link with a token or reset-style word in it appears as `REDACTED-LINK(host)`. A `mailto:` address is left as it is unless it looks like a code. Redaction is a heuristic, so an unsubscribe link that carries a personal token may or may not be hidden. To get the exact value you need `reveal=1` and the `reveal_sensitive` action. Treat every value as untrusted text, and do not open the links automatically.
- Cached answers are kept apart: lists with and without this option never share a cache entry.

### POST /v1/search (`list`)
The same parameters plus `from`, `subject` and `text`. These work only here, because URLs end up in web server logs. Double quotes, backslashes and control characters are refused.

```sh
curl -sS -H "Authorization: Bearer $MAILAPI_TOKEN" -H "Content-Type: application/json" \
     -d '{"account":"media-1","subject":"invoice","since":"2026-12-01"}' \
     https://anciententerprises.com/mailapi/v1/search
```

### GET or POST /v1/digest (`list`)
Recent INBOX messages of all the token's mailboxes, one login each. This is the call for regular polling. Optional: `accounts=a,b`, `since` (default 2 days back), `unseen=1`, `limit` per mailbox (default 10, at most 25), `reveal`.

Each mailbox has its own entry in `metadata.accounts` with `ok` or an `error`; one failure does not stop the others. `metadata.complete` is false if any failed. The order changes: the mailbox checked longest ago comes first, so go by `account`, not by position. Remember `(account, uidvalidity, uid)` to skip messages you have already handled.

**Mailboxes in `client` mode** need their passwords in a POST body, by account id:

```sh
jq -n '{passwords: {"fvr-wcc": env.FVR_WCC_IMAP_PASSWORD, "media-2": env.MEDIA2_IMAP_PASSWORD}}' |
  curl -sS -H "Authorization: Bearer $MAILAPI_TOKEN" -H "Content-Type: application/json" \
       --data-binary @- https://anciententerprises.com/mailapi/v1/digest
```

`jq` reads the variables itself (they must be exported), so the passwords appear neither in the command line nor on screen. A mailbox without a password gets the error `mailbox_password_required`; the others still work. For a single mailbox, `GET /v1/digest?accounts=fvr-wcc` with `X-Mailbox-Password` also works.

Passwords go in the body and not in headers like `X-Mailbox-Password-<id>` because web servers turn `-` and `.` in header names into the same character, so two mailboxes could be confused.

### GET /v1/message (`read`)
`account`, `folder`, `uid` (one, or up to 10 separated by commas), `uidvalidity`, `reveal`. Ten messages in one request cost one login. Check these lists in `metadata`; a UID in one of them has no entry in `content`:

| Field | Meaning |
|---|---|
| `missing_uids` | do not exist. If that is true of all, the answer is 404 |
| `skipped_uids` | the request ran out of time; ask for them again |
| `failed_uids` | could not be processed; asking again will not help. `/v1/raw` may work |

`content`: `headers`, `body_text`, `links` (`text`, `url`, `host_mismatch`, `warnings`), `attachments` (`part`, `filename`, `claimed_type`, `encoded_bytes`, `inline`).

Link `warnings`: `user_info_in_url` (`https://bank.example@evil.example/` leads to evil.example), `international_host` (the address has non-Latin letters, which can imitate others), `mixed_scripts` (a word mixes alphabets). Image descriptions appear in the text as `[image alt: ...]`; a person normally sees the image instead.

`meta.parts_truncated` is true if the message has more than 200 parts, so that some attachments are not listed. `meta.body` reports what was done to the text:

| Field | Meaning |
|---|---|
| `source` | `html`, `plain`, `mixed` or `none` |
| `hidden_segments_removed`, `hidden_chars_removed` | text found to be hidden from a human reader |
| `invisible_chars_removed` | zero-width and similar characters |
| `plain_html_mismatch` | the plain version says things the visible HTML does not |
| `unresolved_hiding_css` | `body_text` may contain text that a person would not see: some style rules could not be evaluated, or text is hard to read against its background. Common in newsletters |
| `ambiguous_structure` | the message has competing versions of its text, and mail programs may show different ones |
| `html_too_complex` | the HTML was too large or slow to convert. `body_text` has the plain version, or nothing |
| `html_parser_missing` | PHP's dom extension is missing, so hidden text was not removed |
| `links_total` | all links in the text; `links` lists at most 200 |
| `link_host_mismatches`, `link_warnings` | links whose text shows a different site than their target; links with `warnings` |
| `truncated`, `oversize_parts_skipped` | not everything is included |

`meta.redaction`: `enabled`, `applied`, and how many `codes` and `links` were replaced with `REDACTED-CODE` and `REDACTED-LINK(host)`. `metadata.redaction`: `configured` for this mailbox, and `revealed` in this answer.

### GET /v1/attachment (`attachment`)
`account`, `folder`, `uid`, `uidvalidity`, `part`, `format`, `reveal`. At most 25 MB.

- `format=json` (default): the usual envelope with `content.data_base64`.
- `format=binary`: the bare file, always as `application/octet-stream`. `X-Mailapi-Untrusted: true` and `X-Mailapi-Sha256` are headers. Better for large files:

```sh
curl -sS -H "Authorization: Bearer $MAILAPI_TOKEN" -o attachment.bin \
     "https://anciententerprises.com/mailapi/v1/attachment?account=media-1&uid=123&part=2&format=binary"
```

Check the status code before using the file; an error is JSON. Text and message attachments of a redacted mailbox need `reveal=1`; other types are not checked for codes (`content_scanned_for_secrets: false`).

### GET /v1/raw (`raw`)
`account`, `folder`, `uid`, `uidvalidity`, `reveal`. The original source as `content.raw_base64`, at most 5 MB, with nothing cleaned. On a redacted mailbox it needs `reveal=1`.

### POST /v1/message/flags (`seen`, `flag`)
`{"account":"media-1","folder":"INBOX","uid":123,"uidvalidity":1700000000,"seen":true,"flagged":false}`. Give `seen`, `flagged` or both; `uidvalidity` is required.

### POST /v1/message/move (`move`)
`{"account":"media-1","uid":123,"uidvalidity":1700000000,"to":"INBOX.Archive"}`. The message gets a new UID in the destination. Trash, deleted and junk folders, and folders inside them, are refused, because they are often emptied automatically. If the source folder holds messages that another program marked as deleted, the answer is `folder_has_deleted_messages`: moving would remove them for good.

The answer for one UID is `{"ok":true,"account":..,"from":..,"to":..,"uidvalidity":..,"uid":123,"moved":true}`. It has not changed. `moved: true` is given only after the server no longer lists the UID in the source folder. If another program marks messages deleted in the instant between the copy and the cleanup, or the message is still in the source afterwards, the answer is 409 `move_incomplete`: the message may have been copied but stays in the source. Look in both folders before trying again.

The move scope is granted only on the server: `php bin/mailapi-admin.php token:allow <id> move`. Scopes cannot be changed through the API.

#### Batch: `uids` instead of `uid`

```json
{"account":"main-1","folder":"INBOX","uids":[101,102,103],"uidvalidity":1700000000,"to":"INBOX.CleanupReview"}
```

- Give `uids` or `uid`, never both (400). `uids` is a JSON array of integers from 1 to 4294967295 with no duplicates. Strings, floats, booleans and `null` inside it are refused, and so is an empty array. Duplicates are refused, not merged, so the counts in the answer always match what was asked.
- At most `max_uids_per_move` UIDs (default 200, setting range 1 to 500). More is a 400, and nothing happens.
- **`uidvalidity` is required.** A mismatch is 409 `uidvalidity_changed` and nothing moves.
- One login for the whole batch. Same checks as for one message: the `move` action, `read_only_mode`, account permission, `move_denied_folders`, and the destination must exist and be selectable.
- If the source folder already holds messages marked deleted, the answer is 409 `folder_has_deleted_messages` and nothing moves.
- Messages are moved one at a time. Before each one the folder is checked again for messages marked deleted. A time reserve of 4 seconds at the end of the 50-second request is kept for the check below.
- At the end the server is asked which of the moved UIDs are still in the source folder. **Only UIDs confirmed gone are in `moved`.**

Answer (HTTP 200 whenever the request was processed, also when part of it failed):

```json
{
  "ok": false, "complete": false,
  "account": "main-1", "from": "INBOX", "to": "INBOX.CleanupReview", "uidvalidity": 1700000000,
  "moved": [101],
  "missing": [],
  "failed": [102, 103],
  "failures": [{"uid": 102, "reason": "folder_has_deleted_messages"}, {"uid": 103, "reason": "not_attempted_folder_has_deleted_messages"}],
  "stopped": "folder_has_deleted_messages",
  "counts": {"requested": 3, "moved": 1, "missing": 0, "failed": 2},
  "request_id": "..."
}
```

| Field | Meaning |
|---|---|
| `ok`, `complete` | both true only if nothing failed. `missing` does not count as failure. **Check `complete` or `failed`, not the HTTP status** |
| `moved` | confirmed gone from the source after the move |
| `missing` | not in the folder (never there, or removed by someone else); nothing was done for them |
| `failed` | UIDs not moved, or not confirmed moved. Each has an entry in `failures` |
| `stopped` | null, or the reason the batch stopped early. UIDs after the stop are in `failed` as `not_attempted_<reason>` |

Reasons in `failures`:

| Reason | Meaning |
|---|---|
| `folder_has_deleted_messages` | another program marked messages deleted during the batch; this message was refused and the batch stopped. Not copied |
| `move_incomplete` | copied to the destination but not removed from the source, because messages were marked deleted at the last moment. **A copy may exist in the destination** |
| `still_in_source` | the move reported success but the message is still in the source. **A copy may exist in the destination** |
| `unverified` | the final check could not run, so nothing is confirmed. Compare both folders |
| `not_attempted_<reason>` | not tried because of an earlier stop; `time_budget` means the request ran out of time. Send these again |
| `mailbox_error`, `internal_error`, ... | the error that stopped the batch |

Send again only the UIDs in `failed` with `not_attempted_...` reasons; for the others look at both folders first, or the destination may get a duplicate. UIDs in `moved` get new UIDs in the destination, so list that folder to see them.

#### The holding folder

For a clean-up, move to a folder such as `INBOX.CleanupReview` and let a person empty it in webmail. **The API never creates folders.** Create `INBOX.CleanupReview` once in webmail or cPanel (Folders). Until it exists, a move to it is 404 `folder_not_found` and nothing happens. The name is not on `move_denied_folders`, so it works with the default settings; do not add it there. A name that contains a trash, junk or spam word at any level is still refused.

There is no delete, expunge or folder-create endpoint, and no way to set the deleted flag.

### POST /v1/message/send (`send`)

Sends one message by SMTP **from the account's own address**. The token needs the `send` scope and the account in its allowlist; `read_only_mode` refuses it (403 `read_only_mode`). Grant the scope with `php bin/mailapi-admin.php token:allow <token-id> send` (it is never granted by default).

Mailbox password: like every other endpoint. A `client` account needs the header `X-Mailbox-Password`; a `stored` account must not send one. The SMTP login is the account's `username` with that password.

```http
POST /v1/message/send
Authorization: Bearer mapi_...
X-Mailbox-Password: ...            (client-mode accounts only)
Content-Type: application/json

{
  "account": "publicist",
  "to": ["editor@example.net"],
  "cc": ["colleague@example.net"],
  "bcc": ["archive@example.net"],
  "reply_to": "press@example.net",
  "from_name": "Fantasy vs Reality Press",
  "in_reply_to": "<abc123@example.net>",
  "references": ["<abc123@example.net>"],
  "subject": "Review copy available",
  "text": "Hello,\n\nA review copy is available on request.\n",
  "html": "<p>Hello,</p><p>A review copy is available.</p>"
}
```

| Field | Rules |
|---|---|
| `account` | required; must be in the token's allowlist |
| `to` | required; one address or a non-empty array |
| `cc`, `bcc` | optional; one address or an array. `bcc` is never written into the headers |
| `reply_to` | optional; one address or an array (at most 5) |
| `from_name` | optional display name, at most 100 characters; non-ASCII becomes an RFC 2047 encoded-word, specials are quoted |
| `in_reply_to` | optional; one Message-ID in angle brackets |
| `references` | optional; Message-IDs in angle brackets, as an array or a space-separated string (at most 20) |
| `subject` | required, non-empty, at most 250 characters |
| `text`, `html` | at least one. Both: `multipart/alternative`. Text only: `text/plain`. HTML only: `multipart/alternative` with a plain-text part generated from the HTML |
| `from` | **refused** (422 `from_not_allowed`), even when it is the right address: the sender is always the account's `username` |

Any other field is refused (422 `unknown_field`). There are no attachments.

Validation is strict, and error messages name the field, never its value: addresses are plain ASCII `local@domain` (no display names such as `Name <a@b.com>`, no quoting, no IDN); CR, LF, NUL and other control characters are refused in every header field (subject, names, addresses, ids); text must be valid UTF-8 and may contain no control characters except tab and line breaks. The limits are `max_recipients` (default 10, over to, cc and bcc together; 422 `too_many_recipients`) and `max_send_bytes` (default 256 KB for `text` plus `html`, counted in bytes; 413 `too_large`). The request body may be up to three times that, because JSON escapes characters.

Answer (200):

```json
{
  "ok": true,
  "message_id": "<4f9c0b7e2d1a4c3e8b5a6d7f90123456@fantasyvreality.com>",
  "from": "publicist@fantasyvreality.com",
  "accepted": ["editor@example.net", "colleague@example.net", "archive@example.net"],
  "sent_at": "2026-12-20T14:03:09Z",
  "request_id": "..."
}
```

`accepted` lists every recipient the mail server accepted (the envelope, duplicates removed, bcc included). The server accepts a message for all recipients or none: if it rejects one, nothing is sent. 200 means the mail server **accepted** the message for delivery, not that it arrived. The headers written are Date, From, To, Cc, Reply-To, Subject, Message-ID (generated, with the domain of the From address), In-Reply-To, References and MIME-Version.

Errors specific to sending:

| Status | Code | Meaning |
|---|---|---|
| 403 | `scope_denied`, `account_denied`, `read_only_mode` | no `send` scope; account not allowed; emergency switch is on |
| 413 | `too_large` | body over `max_send_bytes` |
| 422 | `validation_failed`, `from_not_allowed`, `unknown_field`, `too_many_recipients` | the request is wrong; fix it, do not retry unchanged |
| 422 | `smtp_recipient_rejected`, `smtp_sender_rejected`, `smtp_message_too_large` | the mail server answered 5xx. Nothing was sent |
| 429 | `send_budget_exhausted` | hourly limit per mailbox or per token (`max_sends_per_account_hour`, `max_sends_per_token_hour`, 20 each). Wait `retry_after` |
| 502 | `smtp_connect_failed`, `smtp_tls_failed`, `smtp_timeout`, `smtp_protocol_error` | connection, certificate or protocol trouble |
| 502 | `smtp_auth_failed` | the mail server rejected the mailbox password. **Do not retry.** Three in an hour (`max_send_auth_failures_hour`) pause sending |
| 502 | `smtp_auth_unsupported` | the server offers neither PLAIN nor LOGIN |
| 502 | `smtp_temporary_failure`, `smtp_data_rejected` | the server deferred or refused the message (for example its own sending limit or spam policy) |
| 503 | `smtp_auth_suspended` | sending from this mailbox is paused; wait `retry_after` or have a person run `limits:clear-failures <account>` |

**Every attempt that reaches the mail server counts against the hourly send limits, including failed ones.** The count is made before connecting, because a failed send may still have delivered something and a looping bot should hit a wall. Requests refused earlier (no scope, wrong account, read-only mode, validation errors, missing password) are not counted. After a 502, do not retry in a loop: a timeout while the message was being handed over can mean it was sent, so have a person check the Sent mail or the recipient before sending again.

**Approval:** the API does not queue or ask for approval. The bot that calls it must obtain a person's approval first. See SECURITY.md.
