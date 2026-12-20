# Checks after installing

Do these in order. Use a test mailbox first. The whole list uses about 12 logins; with the default limits (12 per mailbox and 24 in total per hour), spread it over two mailboxes or pause for an hour if you see 429.

```sh
BASE=https://anciententerprises.com/mailapi
export MAILAPI_TOKEN='mapi_xxxxxxxxxxxx_PLACEHOLDER'      # better: let the vault set it
A=(-sS -H "Authorization: Bearer $MAILAPI_TOKEN")
ACC=media-1                                              # a mailbox in stored mode
```

A leading space keeps the `export` line out of the history in many shells, if `HISTCONTROL` includes `ignorespace`.

## 1. The web server exposes nothing

| Command | Expected |
|---|---|
| `curl -sS $BASE/v1/health` | `{"ok":true,"status":"up",...}` |
| `curl -sS http://anciententerprises.com/mailapi/v1/health` | 403 `https_required`, not a redirect and not `ok` |
| `curl -sS -o /dev/null -w '%{http_code}\n' $BASE/.htaccess` | 403 or 404 |
| `curl -sS $BASE/` | 404 `not_found` in JSON, no file list |
| `curl -sS -o /dev/null -w '%{http_code}\n' https://anciententerprises.com/mailapi-private/config.php` | 404 |

If plain HTTP redirects, some other rule does it (for example "Force HTTPS" for the domain). It is safe to leave, but a bot with an `http://` address will then not be noticed.

## 2. Tokens

```sh
curl -sS $BASE/v1/accounts                               # 401 unauthorized
curl "${A[@]}" $BASE/v1/health                           # every check true; read_only_mode false
curl "${A[@]}" $BASE/v1/accounts                         # only this bot's mailboxes
curl "${A[@]}" "$BASE/v1/messages?account=OTHER-BOTS-ID" # 403 account_denied
```

If a correct token gets 401, see "Authorization header" in the README. Repeat the last test with the other bot's token and this bot's mailbox.

## 3. Reading

```sh
curl "${A[@]}" "$BASE/v1/folders?account=$ACC&counts=1"
curl "${A[@]}" "$BASE/v1/messages?account=$ACC&limit=3"   # note uid and uidvalidity
curl "${A[@]}" "$BASE/v1/message?account=$ACC&uid=UID"
curl "${A[@]}" "$BASE/v1/digest?accounts=$ACC"
curl "${A[@]}" "$BASE/v1/messages?account=$ACC&folder=No.Such.Folder"   # 404 folder_not_found
```

- [ ] A message that was unread in webmail is **still unread** after `/v1/message`.
- [ ] Subjects and text with accents are correct.
- [ ] Send yourself an HTML mail containing `<div style="display:none">hidden test</div>`: the words are missing and `hidden_segments_removed` is at least 1.
- [ ] Send yourself "Your verification code is 123456": the text shows `REDACTED-CODE` and `meta.redaction.applied` is true.
- [ ] The same request with `&reveal=1` gives 403 `scope_denied`.

## 4. Search

```sh
curl "${A[@]}" -H 'Content-Type: application/json' -d "{\"account\":\"$ACC\",\"subject\":\"test\"}" $BASE/v1/search
curl "${A[@]}" "$BASE/v1/messages?account=$ACC&subject=test"     # 400: search words only by POST
```

## 5. Attachments

Mail yourself a file of about 15 to 20 MB; list the message to get its `part`.

```sh
curl "${A[@]}" -o got.bin -D - "$BASE/v1/attachment?account=$ACC&uid=UID&part=2&format=binary"
sha256sum got.bin ORIGINAL                                # must match
```

This is the test of streaming on the real server. If it fails with a 500 or an empty answer, look in `~/mailapi-private/logs/`.

## 6. Client mode

```sh
C=main-bot        # a mailbox in client mode; its password in $MAILBOX_PW, set by the vault
curl "${A[@]}" "$BASE/v1/messages?account=$C"                                       # 400 mailbox_password_required
curl "${A[@]}" -H "X-Mailbox-Password: $MAILBOX_PW" "$BASE/v1/messages?account=$C&limit=3"
curl "${A[@]}" -H "X-Mailbox-Password: FAKE-wrong" "$BASE/v1/messages?account=$C"   # 502 mailbox_auth_failed
```

Send the wrong password **once** only. Three failures pause the mailbox, and the mail server may block more.

- [ ] **One wrong password is one failure on the mail server.** Ask HostGator support how many failed logins their mail log shows for this mailbox at that minute, unless you can see that log yourself. If it shows two, set `max_auth_failures_hour` to 1.

Then clear it: `php bin/mailapi-admin.php limits:clear-failures main-bot`.

Check that the password is nowhere on the server. Type it at the prompt; it is not shown:

```sh
cd ~/mailapi-private && read -rs P && printf '%s' "$P" | grep -rlFf - config.php state logs; unset P    # no output
```

## 7. Writes, when you enable them

```sh
php bin/mailapi-admin.php token:allow TOKEN-ID seen,flag,move
curl "${A[@]}" -H 'Content-Type: application/json' \
     -d "{\"account\":\"$ACC\",\"uid\":UID,\"uidvalidity\":VALIDITY,\"flagged\":true}" $BASE/v1/message/flags
curl "${A[@]}" -H 'Content-Type: application/json' \
     -d "{\"account\":\"$ACC\",\"uid\":UID,\"uidvalidity\":VALIDITY,\"to\":\"INBOX.Archive\"}" $BASE/v1/message/move
```

- [ ] Before `token:allow`, both give 403 `scope_denied`.
- [ ] Use a test message for the move. Afterwards it is in the destination exactly once, and no other message has disappeared from the source folder.

### 7b. Batch move and the holding folder

Use a **test mailbox** with about 25 test messages in INBOX. First check, read-only, what the server offers (docs/IMAP-CAPABILITIES.md, part 2) and write the answers into DECISIONS.md.

```sh
# The holding folder does not exist yet: create nothing through the API
curl "${A[@]}" -H 'Content-Type: application/json' \
     -d "{\"account\":\"$ACC\",\"uids\":[UID1,UID2],\"uidvalidity\":VALIDITY,\"to\":\"INBOX.CleanupReview\"}" $BASE/v1/message/move
# expected: 404 folder_not_found, nothing moved
```

Now create `INBOX.CleanupReview` in webmail or cPanel (Email, then Folders; check that no auto-delete filter applies to it) and repeat.

- [ ] 404 `folder_not_found` before the folder exists; after it exists the batch works.
- [ ] Without `uidvalidity`: 400. With a wrong one: 409 `uidvalidity_changed`, and nothing moved.
- [ ] With both `uid` and `uids`: 400. With 201 UIDs (or more than `max_uids_per_move`): 400.
- [ ] Three real UIDs and one that does not exist: `moved` has three, `missing` has one, `complete` is true. In webmail the three are in `INBOX.CleanupReview` exactly once each, and nothing else left INBOX.
- [ ] A batch of 20 and one of 100: `logins` is 1 in the log line, the request stays under 50 seconds, and `complete` is true. **Note the time** (`ms` in the log). If 100 takes more than about 30 seconds, lower `max_uids_per_move`.
- [ ] In webmail, mark one message in INBOX as deleted **without** purging it (some webmail settings do this instead of moving to Trash: if not, use a mail program that can). Then a batch gives 409 `folder_has_deleted_messages`, nothing moves, and the marked message is untouched. Unmark it afterwards.
- [ ] The log line shows `batch` and, after a partial result, `error` `partial:N`.
- [ ] `GET /v1/accounts` still shows the token's actions unchanged, and no endpoint changes them.
- [ ] A move to `INBOX.Trash` or any junk folder is still 403 `destination_denied`.
- [ ] Moved messages are in `INBOX.CleanupReview` with new UIDs, and are still unread if they were unread (a move must not mark them seen).

### 7c. Unsubscribe headers

```sh
curl "${A[@]}" "$BASE/v1/messages?account=$ACC&limit=5&include_unsubscribe=1"
```

- [ ] Newsletters have `list_unsubscribe` (and often `list_unsubscribe_post`); ordinary mail has `null` for both.
- [ ] Messages that were unread in webmail are **still unread**.
- [ ] A list of 100 with `include_unsubscribe=1` either finishes or ends in `time_budget`; note which. If it times out, use a smaller `limit`.
- [ ] On a redacted mailbox, a link with a personal token appears as `REDACTED-LINK(host)`; with `reveal=1` and the action `reveal_sensitive` it appears in full.
- [ ] Without the option the answer has neither field.

### 7d. Sending (only after a person agreed to a test mail)

The automated tests run the SMTP client against a local TLS server on 127.0.0.1 (`tests/smtp_server.php`); it has **never talked to a real mail server**. Check once, with a mailbox you own and a recipient you control:

```sh
php bin/mailapi-admin.php config:set smtp_host mail.example.com       # the host in the mailbox's certificate
php bin/mailapi-admin.php token:allow TOKEN-ID send
curl "${A[@]}" -H 'Content-Type: application/json' \
     -d "{\"account\":\"$ACC\",\"to\":\"you@example.net\",\"subject\":\"mailapi test\",\"text\":\"Hello\"}" $BASE/v1/message/send
```

- [ ] 200 with `message_id`, `from` equal to the mailbox address, `accepted`, `sent_at`; the mail arrives, and its raw source shows a From of the mailbox address, no Bcc header, and a `Message-ID` ending in the mailbox's domain.
- [ ] With `"from":"x@y.com"` in the body: 422 `from_not_allowed`, nothing sent.
- [ ] A token without `send`: 403 `scope_denied`. After `config:set read_only_mode true`: 403 `read_only_mode`.
- [ ] With a wrong mailbox password (client mode): 502 `smtp_auth_failed`; the third one in an hour gives 503 `smtp_auth_suspended`. `limits:clear-failures ACCOUNT` resumes.
- [ ] If `smtp_tls_failed` appears on a remote host, the certificate does not match `smtp_host`: use the host named in the certificate.
- [ ] `limits:show` lists the sends of the last hour; the log line has `rcpts` and `message_id` and no addresses, subject or text.

## 8. Limits and logs

```sh
php bin/mailapi-admin.php limits:show
tail -n 5 ~/mailapi-private/logs/api-$(date -u +%F).log   # metadata only
tail -n 5 ~/mailapi-private/logs/refused-$(date -u +%F).log   # the 401 answers from step 2
php bin/mailapi-admin.php check                           # every line ok, private directory mode 700 included
ls -la ~/mailapi-private ~/public_html/mailapi            # config.php is -rw-------; no error_log in public_html/mailapi
```
