# IMAP capabilities, moves and limits

What the PHP imap extension can and cannot do on this host, how mailapi moves messages because of that, and which questions only the real server can answer. Part 1 is what the code and the PHP documentation say. Part 2 is **not verified**: it needs a read-only check on HostGator, with the exact commands.

This machine has no PHP, no network access to the mail server, and no copy of the PHP source. Part 1 about the PHP and c-client internals is from knowledge of the PHP documentation and source, written down here but **not re-read while writing this**. Check it against the source of the PHP version that HostGator runs if it matters.

## Part 1: what the code and documentation show

### The extension has no MOVE, no UID EXPUNGE and no CAPABILITY

| Wanted | In ext-imap? | Detail |
|---|---|---|
| `UID MOVE` (RFC 6851) | No | `imap_mail_move()` calls c-client's `mail_move()`. That is `COPY` plus `STORE +FLAGS (\Deleted)` on the same messages (the `CP_MOVE` option). The library (UW c-client, unmaintained since about 2007) knows nothing of RFC 6851 |
| `UID EXPUNGE` (UIDPLUS, RFC 4315) | No | `imap_expunge()` calls `mail_expunge()`: a plain `EXPUNGE` that removes **every** message marked `\Deleted` in the open folder. `imap_close($c, CL_EXPUNGE)` does the same. c-client has an internal expunge-by-sequence function, but PHP does not expose it |
| Read `CAPABILITY` | No | There is no function that returns or tests the server's capability list, and none that sends a raw command |
| Another way to reach them | Not without breaking the rules | Only a raw socket, a shell-out to another client, or a different library would give access. This project uses none of them, so UID MOVE and UID EXPUNGE are **not used and not faked** |

So no capability detection is possible from PHP, and none is attempted. If a future version of the extension or another library gets `MOVE`, the place to change is `ImapMailbox::move()`; the batch code in `Kernel::moveBatch()` does not depend on how a single move works.

### How a move works now (`ImapMailbox::move()`)

1. The UID must exist (`imap_msgno`).
2. **Pre-check:** `SEARCH DELETED`. If anything is marked deleted, refuse with 409 `folder_has_deleted_messages`. Nothing has changed yet.
3. `imap_mail_move`: copy to the destination and mark the original `\Deleted`.
4. **Re-check:** `SEARCH DELETED` again. The result may contain only our own UID. If any other message is marked deleted now, another program did it during the move. Then:
   - no `EXPUNGE` is sent,
   - our own `\Deleted` mark is taken off again (`imap_undelete`),
   - the call fails with 409 `move_incomplete`. The copy exists in the destination, and the original stays.
5. `imap_expunge`. By step 4 the only message marked deleted is ours.

### How a batch works (`Kernel::moveBatch()`)

- All input is checked before the login (UIDs, `uidvalidity` present, destination name, scope, read-only mode). One login serves the whole batch.
- Then, with the folder open read-write: UIDVALIDITY must match, the destination must exist and be selectable, and `SEARCH DELETED` must be empty. Only then does anything change.
- Messages are moved **one at a time**, each through the steps above, so there is never a single big `EXPUNGE` at the end that could take other messages with it. The cost is about five IMAP commands per message.
- Any error other than "message gone" stops the batch. The rest go to `failed` as `not_attempted_<reason>`. The same happens when less than 4 seconds are left of the 50-second request.
- **At the end the folder is asked which of the moved UIDs are still there.** A UID still present is `still_in_source`, whatever the earlier steps said. If that question cannot be answered, every attempted UID is `unverified`. `moved` lists only UIDs confirmed gone.
- The answer is built from what happened, never from what was hoped. `complete` is true only if `failed` is empty.

### The race that remains

Without UID EXPUNGE, one window is left: **between the re-check in step 4 and the `EXPUNGE` in step 5.** If another IMAP client marks a different message `\Deleted` in exactly that moment, our `EXPUNGE` removes it for good.

- The window is the time of one IMAP round trip on the same host: normally a few milliseconds. mailapi does not measure it.
- The chance is low for one person, whose webmail marks and expunges in one action. It is not zero.
- It cannot be closed from PHP. It can only be made smaller, or avoided by never moving while other clients may be deleting. A batch makes the window occur once per message, not once per batch, so a long batch has more windows than a single move, each as short as the single one.
- What the guards do cover: messages that were already marked deleted before the batch (refused), and messages marked during the batch before the re-check (no expunge, reported).
- If even that risk is not acceptable, do not grant `move` (`token:deny <id> move`). There is no setting that makes the window zero.

The same risk exists in the single move that was already in the code; this change adds the re-check and so makes it smaller.

### Holding folder

Moves to a holding folder such as `INBOX.CleanupReview` are ordinary moves. **The API does not create folders.** The reasons:

- Creating a folder is a new kind of write, with its own naming, quota and permission questions, and a bot that is fooled could create many.
- The existing design needs a destination that exists and is selectable, and a creator would make a typo into a new folder instead of an error.
- A person creating one folder once in webmail or cPanel takes a minute.

If creation is ever wanted, it must be its own action that cannot be granted by default and is granted only by the admin tool, an explicit parameter (not a side effect of `move`), a fixed prefix (for example only below `INBOX.CleanupReview`), and the same name validation as folders get today. It is not built.

The holding folder is safe because: the API cannot delete or expunge from it either, `INBOX.CleanupReview` is not on `move_denied_folders` (the list matches words like trash, junk and spam at any level of the name), and a person empties it.

One caution: if the mail server or the person's own settings empty that folder automatically (a filter, a cPanel "auto-delete" rule), a move there is a delete in effect. Make sure none applies to it.

## Part 2: needs a read-only check on HostGator

Run these over SSH on the hosting account. None of them logs in, sends a mutating IMAP command, or prints a credential.

### 2.1 ext-imap and c-client version

```sh
php -v | head -n 1
php -m | grep -i '^imap$'
php -i | grep -i -A6 '^imap'
```

The last lines show `IMAP c-Client Version` and `SSL Support`. The command line PHP may differ from the PHP the website uses (cPanel "MultiPHP Manager"). The web side reports only `checks.imap_extension` in `GET /v1/health` with a token; it does not show a version. If the versions may differ, run the command with the same PHP binary the site uses (for example `/opt/cpanel/ea-php82/root/usr/bin/php`), after checking the path with `ls /opt/cpanel`.

### 2.2 Does Dovecot offer MOVE and UIDPLUS?

`CAPABILITY` can be asked before logging in. This opens a connection and closes it again; it sends no login and changes nothing:

```sh
printf 'a1 CAPABILITY\na2 LOGOUT\n' | openssl s_client -crlf -quiet -connect localhost:993 2>/dev/null
```

Look at the line that starts with `* CAPABILITY` (the greeting may already contain `[CAPABILITY ...]`). Note whether `MOVE`, `UIDPLUS` and `IMAP4rev1` are in it. Dovecot normally lists extensions before login, but a few appear only afterwards, so a missing one is not proof. If port 993 is not the right one, `{localhost:143/imap/notls}` in the settings tells which port the app uses: try `-starttls imap -connect localhost:143`.

What the result is for: it shows whether a later move to another library would help (MOVE would remove the whole race). It changes nothing for the code today, because ext-imap cannot use either command (part 1).

### 2.3 Do localhost logins count toward the hourly limit?

No command can show this. HostGator's rule is "30 email checks within an hour" and it does not say what a check is. To learn:

- Ask HostGator support: "Does a login to the mail server from PHP code on the same server (localhost, port 993) count toward the 30 email checks per hour? Is the limit per mailbox or for the whole account? Does a failed login count?"
- Meanwhile mailapi's own counters (`GET /v1/accounts`, `php bin/mailapi-admin.php limits:show`) show only its own logins.

The unauthenticated `CAPABILITY` check in 2.2 is a connection, not a login, but nobody knows whether the host counts it either. Do it once, not in a loop.

### 2.4 Things that only a write check can show

These need a test mailbox and test messages, so they are in docs/TESTING.md, step 7, not here:

- that the batch leaves exactly the requested messages in the destination, once each, and none missing in the source,
- that `imap_search('DELETED')` after the copy shows the moved message (so the re-check sees what it should),
- how long a batch of 20 and of 100 takes (the code has not been timed against a real server; about five commands per message),
- that `imap_overview` for a UID that was expunged returns nothing (the final verification relies on it).

## What is verified and what is not

| Statement | Status |
|---|---|
| Messages are moved one at a time with a re-check before each expunge; verification at the end | Verified by unit tests against fakes (`tests/MoveBatchTest.php`, `tests/ImapMailboxTest.php`) |
| The calls made to ext-imap and their flags | Verified by recorded fakes; not against the real extension |
| ext-imap cannot do UID MOVE, UID EXPUNGE or CAPABILITY | From documentation and memory of the source; not re-read here |
| Dovecot capabilities, c-client version, login counting | **Not verified**: part 2 |
| Real-server behaviour of the whole move | **Not verified**: docs/TESTING.md step 7 |
