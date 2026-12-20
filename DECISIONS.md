# Decisions

## Decided by Clay (December 16, 2026)

| # | Decision | How it is built |
|---|---|---|
| 1 | Read-only at first, writes easy to enable per token | New tokens get `list,read`. `token:allow <id> seen,flag,move`, or one line in `config.php` |
| 2 | One token per bot, with its own mailboxes | The admin tool refuses a mailbox that another token has (`--allow-shared` overrides) |
| 3 | Password per request (`client`) or on the server (`stored`), per mailbox | `account:add --mode=...` requires a choice; `account:mode` switches |
| 4 | Polling once or twice a day, rate set by the client | Replaces the hourly polling in the first brief. Digest looks back 2 days, so runs overlap. Limits adjustable per mailbox, per token and in total |
| 5 | Reading does not mark as seen | Read-only folder open plus PEEK |
| 6 | Redaction on, `reveal=1` only with `reveal_sensitive` | Without that action, `reveal=1` is a 403. Answers report what happened; the log notes each reveal |
| 7 | Main domain, `~/public_html/mailapi/`, private part outside | `~/mailapi-private/` |
| 8 | Little logging, 14 days; attachments up to 25 MB, streamed | One log file per day for valid tokens, a small one for refused requests. Transfer through temporary files |

## Chosen while building: please check

| Choice | Why | To change |
|---|---|---|
| Client mode never uses the cache | Simplest way to be sure a wrong password gets nothing | Costs one login per request; not configurable |
| Digest passwords go in a POST body | Header names per mailbox can collide | - |
| Login limits per mailbox, per token and in total | HostGator does not say what its limit of 30 applies to. The token limit (16 of 24) keeps one bot from using up everything | `max_logins_total_hour`, at most 29; `token:limit` |
| Pause after 3 rejected passwords in an hour | Protects against guessing and server blocks | `max_auth_failures_hour` |
| Message text comes from the HTML version | That is what a person sees, and hidden text can be detected there | `body_preference plain` |
| HTML that would take too long is not converted | Protects the shared CPU. The plain version is used if there is one, and `html_too_complex` is set | `max_html_seconds` for slow mail; the size limits are fixed |
| In lists, unexplained numbers of 4 to 8 digits in subjects are redacted | A list does not know the body, which may say "your code is in the subject". Years and labelled numbers ("Invoice 482913", "Order #48291") stay | `account:redact <id> off` |
| Answers given with `reveal=1` are never cached | They can hold live codes | - |
| The digest starts with the mailbox checked longest ago | If time or logins run out, it is not always the same mailboxes that miss out | - |
| `send` is a grantable scope, never a default; `delete` stays reserved | Sending leaves the mailbox, so it is opt-in per token with `token:allow <id> send`. Permanent delete and EXPUNGE stay impossible through the API | `token:allow`, `token:deny` |
| Direct sending, no queue; approval is the calling bot's job | Decided by the owner. The API cannot know who approved what, so SECURITY.md makes the bot responsible | - |
| The sender is always the account's `username`; `from` and unknown fields are refused | A fooled bot cannot spoof another identity or add headers | - |
| SMTP only over implicit TLS (port 465); ports 25 and 587 refused | No plain-text or STARTTLS downgrade is possible | `smtp_port` |
| SMTP certificate always checked except for `localhost`/`127.0.0.1`, where `smtp_tls_verify` (default false) decides | Mirrors IMAP: a certificate never matches "localhost", so loopback tolerates it, anything else needs a valid one. Setting false for a remote host has no effect | `smtp_tls_verify` |
| AUTH: PLAIN preferred, LOGIN as fallback, only if advertised; a password rejection stops at once | Over TLS both are equal; one wrong password costs one failure | - |
| Send counters are bumped before connecting, failed sends count; validation errors do not | A failed send may still have delivered something, and a looping bot must hit a limit. Bad requests cost nothing at the mail server and are covered by the ordinary request limit | `max_sends_per_account_hour`, `max_sends_per_token_hour` |
| Three SMTP password rejections an hour pause sending, separately from the IMAP pause | The same password protects both, but SMTP has its own server-side lockout | `max_send_auth_failures_hour` |
| One recipient rejected by the server: nothing is sent | Partial delivery would be hard for a bot to reason about | - |
| HTML-only mail gets a plain part made by HtmlToText | Clients and spam filters expect a text alternative; there is no attachment support | - |
| EHLO name is `smtp_helo_name`, or the domain of the From address | A shared host's own name is not known to PHP | `smtp_helo_name` |
| Moves to trash, deleted and junk folders refused, and to folders inside them | Often emptied automatically, so a move would be a delete | `move_denied_folders` |
| Moves refused if the folder has messages marked deleted, and checked again before each expunge | The imap extension would remove them too. It has no UID MOVE or UID EXPUNGE, so these two checks are all there is. A few milliseconds of risk remain between the second check and the expunge | not configurable |
| Batch move: one at a time, one login, final check of what is gone | One big expunge at the end could take messages that another program marked meanwhile. `moved` lists only UIDs the server confirms gone; a stop part way puts the rest in `failed` | `max_uids_per_move` |
| Batch needs `uidvalidity`; duplicates in `uids` are refused | A batch must name the folder generation it means; duplicates are a client bug and would make the counts disagree with the request | - |
| A batch that fails part way is still HTTP 200, with `complete: false` | Some UIDs may have moved, so an error status would hide that. Clients check `complete` and `failed` | - |
| The API never creates folders; `INBOX.CleanupReview` is made once by hand in webmail or cPanel | A move needs an existing destination, so a typo is an error and a fooled bot cannot make folders. It is not on `move_denied_folders`, so it works by default | - |
| `include_unsubscribe=1` adds `list_unsubscribe` and `list_unsubscribe_post` to lists and search, off by default, not in the digest | One header fetch per message costs time, and most callers do not need it. Values are cleaned, limited to 1000 characters, restricted to http, https and mailto targets, and redacted like every other header on a redacted mailbox | - |
| A mail server other than localhost needs TLS with a valid certificate | Otherwise the password could be intercepted | not configurable |
| With redaction on, raw source and text attachments need `reveal=1` | They cannot be redacted reliably | `account:redact <id> off` |
| A valid token still works from an address blocked for wrong tokens | Otherwise others behind the same address could lock a bot out | - |
| Plain HTTP gets an error, not a redirect | A redirect would hide a bot that sends its token unencrypted | - |
| Search words only by POST | URLs are logged by the web server | - |
| Digest covers INBOX only, headers only | One login and little data per mailbox | - |
| Scope changes stay in the admin tool | No API action can grant or change scopes, move included | - |
| `read_only_mode` switch, off | Stops all writes at once in an emergency | `config:set read_only_mode true` |

## All settings

Change with `php bin/mailapi-admin.php config:set <name> <value>`; see `config:show`.

| Setting | Default | Meaning |
|---|---|---|
| `imap_server` | `{localhost:993/imap/ssl/novalidate-cert}` | mail server; alternative `{localhost:143/imap/notls}` |
| `imap_open_timeout`, `imap_read_timeout` | 10, 20 | seconds; shortened when a request has less time left |
| `read_only_mode` | false | refuse all writes, sending included |
| `smtp_host`, `smtp_port` | `localhost`, 465 | SMTP over implicit TLS. HostGator: `mail.fantasyvreality.com`, 465. A mailbox may override both in `config.php` |
| `smtp_timeout` | 15 | seconds to connect and for each reply; allowed 3 to 30 |
| `smtp_tls_verify` | false | only applies to localhost; any other host is always verified |
| `smtp_helo_name` | empty | EHLO name; empty means the domain of the From address |
| `max_recipients` | 10 | to + cc + bcc in one message; allowed 1 to 50 |
| `max_send_bytes` | 262144 | `text` plus `html`; allowed 1024 to 1048576 |
| `max_sends_per_account_hour`, `max_sends_per_token_hour` | 20, 20 | sends per hour; allowed 1 to 100 |
| `max_send_auth_failures_hour` | 3 | SMTP password rejections before sending pauses |
| `move_denied_folders` | trash, deleted, junk, spam and similar names in seven languages | compared with every level of the folder name, for all mailboxes |
| `max_logins_per_account_hour` | 12 | per mailbox; `account:limit` overrides it for one |
| `max_logins_per_token_hour` | 16 | per token; `token:limit` overrides it for one |
| `max_logins_total_hour` | 24 | all mailboxes together |
| `max_auth_failures_hour` | 3 | rejected passwords before the pause |
| `rate_per_minute`, `rate_per_hour` | 20, 200 | requests per token |
| `auth_failures_per_ip_15min` | 20 | wrong tokens per address |
| `cache_ttl` | 120 | seconds, stored mode only; 0 turns it off |
| `list_limit_default`, `list_limit_max` | 25, 100 | messages per list |
| `digest_limit_default`, `digest_limit_max` | 10, 25 | messages per mailbox |
| `digest_since_days` | 2 | days to look back |
| `digest_time_budget` | 40 | seconds before remaining mailboxes are skipped |
| `max_uids_per_read` | 10 | messages per read request |
| `max_uids_per_move` | 200 | UIDs in one batch move; allowed 1 to 500. Each takes about five IMAP commands, so lower it if batches run out of time |
| `max_read_seconds` | 25 | after this, the remaining messages of a read request are skipped |
| `max_text_bytes` | 2 MB | text read per message, all parts together |
| `max_html_seconds` | 3 | time to convert the HTML of one message |
| `max_body_chars` | 60000 | text per message |
| `max_attachment_bytes` | 25 MB | |
| `max_raw_bytes` | 5 MB | held in memory, not streamed |
| `body_preference` | html | or `plain` |
| `trusted_proxies` | none | addresses whose `X-Forwarded-Proto` counts |
| `log_days` | 14 | |
| `log_max_bytes` | 3 MB | per file; a busy day keeps its newest two files |

Per mailbox: mode, redaction (on), login limit, optional own server. Per token: mailboxes, actions, login limit, optional expiry date (none by default).

Fixed in the code: 50 seconds per request. The app checks the clock itself, because PHP's own limit does not count time spent waiting for the mail server. Per message: 200 parts and 200 links; HTML of 512 KB, 60,000 tags and 300 attributes per tag; 200 KB of style sheets. The log of refused requests stops at 256 KB a day. Whenever a message goes over a limit, a field in the answer says so.

## Not verified

- The code has not run with the real imap extension or a real mail server. The tests check which calls it makes, not how the server reacts.
- `.htaccess` has not run on LiteSpeed or Apache.
- Whether HostGator counts logins from localhost, and for what its limit applies.
- Whether one wrong password counts as exactly one failure on the mail server. All login methods except PLAIN are turned off so that the imap extension has nothing else to try.

- Whether the real ext-imap and Dovecot behave as [docs/IMAP-CAPABILITIES.md](docs/IMAP-CAPABILITIES.md) assumes: no UID MOVE or UID EXPUNGE in the extension, which capabilities Dovecot offers, which c-client version runs, how long a batch of moves takes, and what is left of the expunge race (a few milliseconds per message). That document has the read-only commands.
- That a header fetch for `include_unsubscribe` never sets `\Seen` on the real server. The folder is opened read-only, which already prevents it; the check is in docs/TESTING.md.

docs/TESTING.md covers all but the third; the fifth is covered by docs/IMAP-CAPABILITIES.md and TESTING.md step 7.
