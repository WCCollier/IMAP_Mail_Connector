# mailapi

A small JSON API over HTTPS for reading several mailboxes, built for bots that can only use port 443. Plain PHP 8.2 with the imap extension, no Composer packages. It connects to the mail server on the same host over IMAP.

- Each bot has its own token, limited to its own mailboxes and actions.
- Tokens are read-only unless you add write actions. There is no delete. Sending (`send`) is a separate scope, from the account's own address only, with hourly limits.
- Reading never marks a message as seen.
- Mail text is cleaned (common forms of hidden text, scripts and invisible characters removed) and labelled untrusted.

Other documents: [docs/API.md](docs/API.md) (endpoints), [docs/IMAP-CAPABILITIES.md](docs/IMAP-CAPABILITIES.md) (what the imap extension can do, moves, open questions), [docs/TESTING.md](docs/TESTING.md) (checks after installing), [SECURITY.md](SECURITY.md) (risks for AI agents), [DECISIONS.md](DECISIONS.md) (every default).

> **Not tested yet:** the unit tests use a fake mailbox, and a local test server for SMTP. The code has not run against the real imap extension, a real mail server, LiteSpeed or Apache. Work through docs/TESTING.md before giving a token to a bot.

## Where the files go

`anciententerprises.com` is the main domain of the account, so its web root is `~/public_html`.

| From this package | To the server | Public? |
|---|---|---|
| `app/`, `bin/` | `~/mailapi-private/app/`, `~/mailapi-private/bin/` | no |
| `public/index.php`, `public/.htaccess` | `~/public_html/mailapi/` | yes |
| created by `init`: `config.php`, `state/`, `logs/` | `~/mailapi-private/` | no |
| `tests/`, `docs/`, `*.md`, `config.example.php` | do not upload | |

The address is then `https://anciententerprises.com/mailapi/`.

If you choose another private directory, change the `$home` line in `public/index.php`.

## Install

1. Upload the files as in the table, with cPanel File Manager or SFTP. `.htaccess` starts with a dot, so turn on the display of hidden files to see it.
2. Open a shell: cPanel's Terminal, or SSH if your plan has it. Without a shell, see the next section.
3. Create the config and check the setup:

   ```sh
   cd ~/mailapi-private
   php -v                              # must be 8.2 or newer, "cli"
   php bin/mailapi-admin.php init
   php bin/mailapi-admin.php check
   ```

   `init` also sets `~/mailapi-private` itself to mode 700, and `check` reports it if that changes.

   The shell's `php` can be a different version from the website's. If it is too old, ask HostGator support for the path of the PHP 8.2 command-line binary and use that path instead of `php`.
4. Add mailboxes and one token per bot (below).
5. Follow [docs/TESTING.md](docs/TESTING.md).

### Without a shell on the server

Run the admin tool on your own computer, in a copy of `app/` and `bin/` (PHP 8.2 or a PHP container in an interactive terminal). Then upload the resulting `config.php` to `~/mailapi-private/` and set its permissions to 600. Set the private directory itself to 700. `state/` and `logs/` are created on the first request. Delete the local copy of `config.php` afterwards if it holds stored passwords.

## Mailboxes

Choose how the mailbox password is handled, per mailbox:

| Mode | Where the password is | Effect |
|---|---|---|
| `client` | Only with the bot, sent in each request | Nothing to steal from the server's config. No caching, so every request is a login. |
| `stored` | In `config.php` on the server, mode 600, readable text | The bot never knows it. Answers are reused for 2 minutes. |

```sh
php bin/mailapi-admin.php account:add main-bot --user=bot@example.com --mode=client
php bin/mailapi-admin.php account:add media-1 --user=media@example.com --mode=stored   # asks for the password
php bin/mailapi-admin.php account:mode media-1 client       # switch; deletes the stored password
php bin/mailapi-admin.php account:passwd media-1            # after changing it in cPanel
php bin/mailapi-admin.php account:redact media-1 off        # redaction is on by default
php bin/mailapi-admin.php account:limit media-1 6           # logins per hour
php bin/mailapi-admin.php account:test media-1              # one real login
php bin/mailapi-admin.php account:remove media-1
```

Passwords are typed at a prompt that does not show them. They cannot be given as arguments, so they stay out of the shell history.

## Tokens

One token per bot. The tool refuses to give a mailbox to a second token unless you add `--allow-shared`.

```sh
php bin/mailapi-admin.php token:mint "Main Grok Bot" --accounts=main-bot
php bin/mailapi-admin.php token:mint "Media Manager" --accounts=media-1,media-2 --actions=list,read,attachment
php bin/mailapi-admin.php token:list
php bin/mailapi-admin.php token:set <token-id> --accounts=media-1,media-2,media-3
php bin/mailapi-admin.php token:limit <token-id> 12    # logins per hour for this bot
php bin/mailapi-admin.php token:rotate <token-id>      # new secret; the old one stops at once
php bin/mailapi-admin.php token:revoke <token-id>
```

The token is shown once; the server keeps only its hash. Without `--actions`, a token gets `list` and `read`.

| Action | Allows |
|---|---|
| `list` | folders, message lists, search, digest |
| `read` | message text |
| `attachment` | attachment download |
| `raw` | original message source |
| `seen`, `flag`, `move` | mark seen/unseen, flag/unflag, move one message or a batch to a folder that already exists |
| `reveal_sensitive` | `reveal=1`, which turns redaction off for one request |

### Turn writes on for one bot

```sh
php bin/mailapi-admin.php token:allow <token-id> seen,flag,move
```

This takes effect on the next request. `token:deny` undoes it. The same change by hand is one line in `config.php`: add `'seen', 'flag', 'move'` to that token's `actions`. To stop all writes at once: `config:set read_only_mode true`.

### Sending mail

`POST /v1/message/send` sends a message by SMTP over implicit TLS (port 465), always **from the account's own address** (`username`). A client cannot choose the sender. It needs the `send` scope, which no token has by default:

```sh
php bin/mailapi-admin.php token:allow <token-id> send      # token:deny undoes it
```

Settings (`config:set <name> <value>`): `smtp_host` (default `localhost`; for HostGator use the mail host, e.g. `mail.fantasyvreality.com`), `smtp_port` (465; 25 and 587 are refused because only implicit TLS is spoken), `smtp_timeout` (15 s), `smtp_tls_verify`, `smtp_helo_name`, `max_recipients` (10, at most 50), `max_send_bytes` (256 KB), `max_sends_per_account_hour` and `max_sends_per_token_hour` (20 each, 1 to 100), `max_send_auth_failures_hour` (3). The certificate is always checked for any host except `localhost`/`127.0.0.1`, where `smtp_tls_verify` (default off, like IMAP's `novalidate-cert`) applies. One mailbox can use another host with `smtp_host` (and `smtp_port`) in its entry in `config.php`.

There is no queue and no approval step in the API: **the calling bot must get a person's approval before it calls it.** `read_only_mode` also stops sending. Details, errors and an example: [docs/API.md](docs/API.md); risks: [SECURITY.md](SECURITY.md).

### Clean-up with a holding folder

To let a bot sort out an inbox without any way to delete: create the folder **once by hand** in webmail or cPanel, for example `INBOX.CleanupReview` (the API never creates folders). Grant the bot `move` with `token:allow`, and it can move up to `max_uids_per_move` (default 200) messages per request with one login: `POST /v1/message/move` with `uids`. Emptying the holding folder stays a person's job in webmail. Scopes can be changed only with the admin tool, never through the API. Details and the answer format: [docs/API.md](docs/API.md); what the imap extension can and cannot do, and what is still unchecked: [docs/IMAP-CAPABILITIES.md](docs/IMAP-CAPABILITIES.md).

## Login limits

HostGator says shared customers "may not exceed 30 email checks within an hour" ([source](https://www.hostgator.com/help/article/account-limits-summary)). It does not say whether that is per mailbox or for the whole hosting account, so mailapi limits both: 12 logins per hour for each mailbox and 24 in total. Each token may use 16 of the 24, so one bot cannot use them all. Above that it answers 429 without contacting the mail server.

- mailapi counts only its own logins. Webmail, phones and mail programs may use the same allowance.
- One request makes one login per mailbox. Whether the server also counts a rejected password once is a check in docs/TESTING.md. Reading 10 messages in one request costs one login; reading them one by one costs 10.
- Polling once or twice a day stays far below the limits. A digest needs one login per mailbox, so with more than 16 mailboxes for one bot, raise its limit or split the digest over several hours.

```sh
php bin/mailapi-admin.php limits:show
php bin/mailapi-admin.php config:set max_logins_total_hour 20      # 29 at most
```

After 3 rejected passwords in an hour, logins to that mailbox pause. Correct the password, then run `limits:clear-failures <account>` or wait.

If requests fail with `internal_error` and the log says `RuntimeException@WindowStore.php`, a counter file is damaged, for example after the disk was full. Run `limits:reset`. It sets all counters to zero, so wait an hour before using the full login limits again.

## Cached mail

In `stored` mode, answers are kept in `~/mailapi-private/state/cache/` and reused for 2 minutes. Expired files are deleted at the next request, whenever that is. To delete them on time, add a cron job in cPanel that runs every 5 minutes, with the full paths of PHP and your home directory:

```
*/5 * * * * /path/to/php /home/CPANEL_USER/mailapi-private/bin/mailapi-admin.php cache:sweep
```

It prints nothing and does not contact the mail server. If you prefer no cache at all: `config:set cache_ttl 0`. `cache:purge` deletes everything now.

## Logs

`~/mailapi-private/logs/api-YYYY-MM-DD.log` has one JSON line per request with a valid token: time, request id, token id, account, endpoint, status, duration, number of logins, and whether `reveal` was used. For sends also the number of recipients and the generated Message-ID. It never holds passwords, tokens, search words, subjects, addresses or mail content. Files are deleted after 14 days (`config:set log_days 30`). Deletion happens at the first request of a day, so old files stay while nobody uses the API.

Requests without a valid token, or above the request limit, go to `refused-YYYY-MM-DD.log`. That file stops at 256 KB a day, so strangers cannot fill the disk or push out the main log.

The web server has its own access log, which records URLs. URLs contain account ids, folder names and UIDs. Search words and passwords are never accepted in a URL.

## Web server notes

- **HTTPS:** plain HTTP gets a 403, not a redirect, because a redirect would hide a bot that sends its token unencrypted. The app looks at `HTTPS` and `REQUEST_SCHEME`, which Apache and LiteSpeed set themselves. `X-Forwarded-Proto` is ignored unless the sender's address is in `trusted_proxies`. If you put a proxy or CDN in front, it can read tokens, passwords and mail.
- **Authorization header:** the probe showed that it reaches PHP. `.htaccess` also passes it on through a rewrite rule. If tokens still arrive empty after a server change, try the commented `CGIPassAuth On` line.
- **Rewriting:** if `/mailapi/v1/health` gives a 404 from the web server, try `/mailapi/index.php/v1/health`. If only that works, rewriting is off; use the second form.
- **Other rules:** if you later install a site in `~/public_html`, check that its `.htaccess` does not interfere with `/mailapi/`.

## Connection to the mail server

The default is `{localhost:993/imap/ssl/novalidate-cert}`. It works even if the mail server refuses passwords on unencrypted connections. The certificate is not checked because it does not match `localhost`; the connection never leaves the machine. The alternative is `{localhost:143/imap/notls}`:

```sh
php bin/mailapi-admin.php config:set imap_server '{localhost:143/imap/notls}'
```

For any host other than localhost, `novalidate-cert` and `notls` are refused and `/ssl` or `/tls` is required.

## Update, back up, remove

- **Update:** replace `app/`, `bin/` and the two public files. Keep `config.php`.
- **Back up:** `config.php` may contain passwords. cPanel backups include it.
- **Remove:** delete `~/public_html/mailapi/` and `~/mailapi-private/`, then change the mailbox passwords that were stored.

## Tests

```sh
docker run --rm --network none -v "$PWD":/app:ro -w /app php:8.2-cli php tests/run.php
```
