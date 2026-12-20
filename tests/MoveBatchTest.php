<?php
declare(strict_types=1);

/*
 * Batch POST /v1/message/move and the holding-folder workflow. Runs after KernelTest.php (alphabetical
 * file order), which defines Rig. The fake mailbox mirrors ImapMailbox::move(): it refuses while any
 * message is marked deleted. What the real server does is checked by docs/TESTING.md, not here.
 */

use MailApi\ApiError;
use MailApi\Config;
use MailApi\Response;

$status = static function (int $status, ?string $code, Response $r, string $note = ''): array {
    T::same([$status, $code], [$r->status, $r->data['error']['code'] ?? null], $note);
    return $r->data;
};
/** A rig whose mailbox holds messages 1..$n and really removes what is moved. */
$rig = static function (array $settings = [], array $actions = ['list', 'move'], int $n = 3): Rig {
    $r = new Rig($settings, $actions);
    for ($i = 1; $i <= $n; $i++) {
        $r->box->messages[$i] = FakeMailbox::message($i, "m$i", FakeMailbox::text('text', 'plain', 'b'), ['1' => 'b']);
    }
    $r->box->removeOnMove = true;
    return $r;
};
$batch = ['account' => 'one', 'uids' => [1, 2, 3], 'uidvalidity' => 777, 'to' => 'INBOX.CleanupReview'];
$post = static fn (Rig $r, array $over = [], array $drop = []): Response
    => $r->post('/v1/message/move', array_diff_key($over + $batch, array_flip($drop)));

T::test('batch move: happy path, one login, structured answer', static function () use ($status, $rig, $batch, $post): void {
    $r = $rig();
    $d = $status(200, null, $post($r));
    T::same(true, $d['ok']);
    T::same(true, $d['complete']);
    T::same([[1, 2, 3], [], []], [$d['moved'], $d['missing'], $d['failed']]);
    T::same([], $d['failures']);
    T::same(['requested' => 3, 'moved' => 3, 'missing' => 0, 'failed' => 0], $d['counts']);
    T::same(['one', 'INBOX', 'INBOX.CleanupReview', 777, null], [$d['account'], $d['from'], $d['to'], $d['uidvalidity'], $d['stopped']]);
    T::same(['move 1 INBOX.CleanupReview', 'move 2 INBOX.CleanupReview', 'move 3 INBOX.CleanupReview'], $r->box->calls);
    T::same(1, count($r->opens), 'the whole batch uses one login');
    T::same(false, $r->opens[0][2], 'opened read-write');
    T::same(true, $r->box->closed);
    T::has('"logins":1', $r->log());
    T::has('"batch":3', $r->log());
    T::lacks('uids', $r->log());
});

T::test('batch move: the holding folder is allowed and not on the denied list', static function () use ($status, $rig, $post): void {
    T::same([], array_filter(Config::DEFAULTS['move_denied_folders'], static fn (string $f): bool => str_contains($f, 'cleanup') || str_contains($f, 'review')));
    $r = $rig();
    $status(200, null, $post($r, ['to' => 'INBOX.CleanupReview']));
    // The API never creates a folder: one that does not exist is an error and nothing moves.
    $r2 = $rig();
    $status(404, 'folder_not_found', $post($r2, ['to' => 'INBOX.CleanupReview2']));
    T::same([], $r2->box->calls);
    $status(404, 'folder_not_found', $post($r2, ['to' => 'INBOX.Parent']), 'not selectable');
    T::same([], $r2->box->calls);
});

T::test('batch move: missing UIDs are reported, not failed', static function () use ($status, $rig, $post): void {
    $r = $rig();
    $d = $status(200, null, $post($r, ['uids' => [1, 9, 3, 8]]));
    T::same([[1, 3], [9, 8], []], [$d['moved'], $d['missing'], $d['failed']]);
    T::same(true, $d['complete']);
    T::same(['requested' => 4, 'moved' => 2, 'missing' => 2, 'failed' => 0], $d['counts']);
    // all missing: nothing to do, nothing changes
    $r2 = $rig();
    $d = $status(200, null, $post($r2, ['uids' => [8, 9]]));
    T::same([[], [8, 9], []], [$d['moved'], $d['missing'], $d['failed']]);
    T::same([], $r2->box->calls);
    // gone between the check and the move (another program removed it)
    $r3 = $rig();
    $r3->box->beforeMove[2] = static function (FakeMailbox $b): void {
        unset($b->messages[2]);
    };
    $d = $status(200, null, $post($r3));
    T::same([[1, 3], [2], []], [$d['moved'], $d['missing'], $d['failed']]);
});

T::test('batch move: a failure part way keeps what was moved and fails the rest', static function () use ($status, $rig, $post): void {
    $r = $rig();
    $r->box->moveErrors[2] = new ApiError(502, 'mailbox_error', 'The mail server returned an error.');
    $d = $status(200, null, $post($r));
    T::same(false, $d['ok']);
    T::same(false, $d['complete']);
    T::same([[1], [], [2, 3]], [$d['moved'], $d['missing'], $d['failed']]);
    T::same([['uid' => 2, 'reason' => 'mailbox_error'], ['uid' => 3, 'reason' => 'not_attempted_mailbox_error']], $d['failures']);
    T::same('mailbox_error', $d['stopped']);
    T::same(['move 1 INBOX.CleanupReview'], $r->box->calls);
    T::same(['requested' => 3, 'moved' => 1, 'missing' => 0, 'failed' => 2], $d['counts']);
    T::has('"error":"partial:2"', $r->log());
    T::same(1, count($r->opens));
});

T::test('batch move: UIDVALIDITY is required and a mismatch moves nothing', static function () use ($status, $rig, $post): void {
    $r = $rig();
    $status(400, 'invalid_parameter', $post($r, [], ['uidvalidity']));
    $status(400, 'invalid_parameter', $post($r, ['uidvalidity' => null]));
    T::same([], $r->opens, 'refused before any login');
    $status(409, 'uidvalidity_changed', $post($r, ['uidvalidity' => 776]));
    T::same([], $r->box->calls);
    T::same(3, count($r->box->messages));
});

T::test('batch move: size limit and the setting range', static function () use ($status, $rig, $post): void {
    $r = $rig(['max_uids_per_move' => 3], ['list', 'move'], 5);
    $status(400, 'invalid_parameter', $post($r, ['uids' => [1, 2, 3, 4]]));
    T::same([], $r->opens);
    $status(200, null, $post($r, ['uids' => [1, 2, 3]]));
    T::same(200, Config::DEFAULTS['max_uids_per_move']);
    foreach ([1, 200, 500] as $ok) {
        Config::checkSetting('max_uids_per_move', $ok);
    }
    foreach ([0, 501, '10', 1.5, null] as $bad) {
        $threw = false;
        try {
            Config::checkSetting('max_uids_per_move', $bad);
        } catch (InvalidArgumentException) {
            $threw = true;
        }
        T::true($threw, var_export($bad, true));
    }
    $big = $rig([], ['list', 'move'], 1);
    $status(400, 'invalid_parameter', $post($big, ['uids' => range(1, 201)]), 'default limit is 200');
});

T::test('batch move: strict UID validation', static function () use ($status, $rig, $post): void {
    $r = $rig();
    $bad = [[], 'abc', '1,2', [1, '2'], ['1'], [0], [-1], [4294967296], [1.5], [true], [null], [1, 1], ['a' => 1], [[1]], [1, 2, null], 7];
    foreach ($bad as $i => $uids) {
        $status(400, 'invalid_parameter', $post($r, ['uids' => $uids]), "case $i");
    }
    // the limits themselves are fine
    $r2 = $rig();
    $r2->box->messages[4294967295] = FakeMailbox::message(4294967295, 'x', FakeMailbox::text('text', 'plain', 'b'), ['1' => 'b']);
    $d = $status(200, null, $post($r2, ['uids' => [4294967295]]));
    T::same([4294967295], $d['moved']);
    T::same([], $r->opens, 'invalid input is refused before any login');
    // errors never repeat a value
    T::lacks('4294967296', $post($r, ['uids' => [4294967296]])->body());
});

T::test('batch move: uid and uids together are refused; single UID still works', static function () use ($status, $rig, $post): void {
    $r = $rig();
    $status(400, 'invalid_parameter', $post($r, ['uid' => 1]));
    $status(400, 'invalid_parameter', $r->post('/v1/message/move', ['account' => 'one', 'uid' => [1, 2], 'uidvalidity' => 777, 'to' => 'INBOX.Archive']));
    T::same([], $r->opens);
    // null or empty uid does not count as given
    $d = $status(200, null, $post($r, ['uid' => null, 'uids' => [1]]));
    T::same([1], $d['moved']);
});

T::test('batch move: scope, read-only mode and accounts are enforced before any login', static function () use ($status, $rig, $post): void {
    $noScope = $rig([], ['list']);
    $status(403, 'scope_denied', $post($noScope));
    $off = $rig(['read_only_mode' => true]);
    $status(403, 'read_only_mode', $post($off));
    $other = new Rig([], ['move'], ['two']);
    $status(403, 'account_denied', $post($other));
    T::same([], [...$noScope->opens, ...$off->opens, ...$other->opens]);
    T::same([], [...$noScope->box->calls, ...$off->box->calls]);
});

T::test('batch move: denied and same destination', static function () use ($status, $rig, $post): void {
    $r = $rig();
    foreach (['INBOX.Trash', 'INBOX.Junk', 'Deleted Items', 'INBOX.Trash.Old', 'INBOX.Papierkorb'] as $f) {
        $status(403, 'destination_denied', $post($r, ['to' => $f]), $f);
    }
    $status(400, 'invalid_parameter', $post($r, ['to' => 'INBOX']), 'same folder');
    $status(400, 'invalid_parameter', $post($r, [], ['to']));
    T::same([], $r->opens);
    T::same([], $r->box->calls);
});

T::test('single move: request and response shape are unchanged', static function () use ($status, $rig): void {
    $r = $rig();
    $res = $r->post('/v1/message/move', ['account' => 'one', 'uid' => 2, 'uidvalidity' => 777, 'to' => 'INBOX.Archive']);
    $d = $status(200, null, $res);
    T::same(['ok' => true, 'account' => 'one', 'from' => 'INBOX', 'to' => 'INBOX.Archive', 'uidvalidity' => 777, 'uid' => 2, 'moved' => true],
        array_diff_key($d, ['request_id' => 1]));
    T::same(['move 2 INBOX.Archive'], $r->box->calls);
    $status(404, 'message_not_found', $r->post('/v1/message/move', ['account' => 'one', 'uid' => 2, 'uidvalidity' => 777, 'to' => 'INBOX.Archive']));
    $status(400, 'invalid_parameter', $r->post('/v1/message/move', ['account' => 'one', 'uid' => 1, 'to' => 'INBOX.Archive']), 'uidvalidity still required');
    // moving a single message to the holding folder works the same way
    $status(200, null, $r->post('/v1/message/move', ['account' => 'one', 'uid' => 1, 'uidvalidity' => 777, 'to' => 'INBOX.CleanupReview']));
});

T::test('single move: a message still in the source is never reported as moved', static function () use ($status, $rig): void {
    $r = $rig();
    $r->box->stuck = [2];
    $d = $status(409, 'move_incomplete', $r->post('/v1/message/move', ['account' => 'one', 'uid' => 2, 'uidvalidity' => 777, 'to' => 'INBOX.Archive']));
    T::true(!isset($d['moved']));
    $status(200, null, $r->post('/v1/message/move', ['account' => 'one', 'uid' => 1, 'uidvalidity' => 777, 'to' => 'INBOX.Archive']));
});

T::test('batch move: messages already marked deleted stop everything', static function () use ($status, $rig, $post): void {
    $r = $rig([], ['list', 'move'], 4);
    $r->box->messages[4]['ov']['deleted'] = true;       // another program marked it and has not expunged
    $status(409, 'folder_has_deleted_messages', $post($r));
    T::same([], $r->box->calls);
    T::same(4, count($r->box->messages));
    // with only missing UIDs requested there is nothing to expunge, so nothing to refuse
    $d = $status(200, null, $post($r, ['uids' => [50]]));
    T::same([50], $d['missing']);
});

T::test('batch move: deleted messages appearing mid-batch stop it and are reported', static function () use ($status, $rig, $post): void {
    $r = $rig([], ['list', 'move'], 5);
    $r->box->beforeMove[3] = static function (FakeMailbox $b): void {
        $b->messages[5]['ov']['deleted'] = true;        // another client marks a message during the batch
    };
    $d = $status(200, null, $post($r, ['uids' => [1, 2, 3, 4]]));
    T::same([[1, 2], [3, 4]], [$d['moved'], $d['failed']]);
    T::same([['uid' => 3, 'reason' => 'folder_has_deleted_messages'], ['uid' => 4, 'reason' => 'not_attempted_folder_has_deleted_messages']], $d['failures']);
    T::same('folder_has_deleted_messages', $d['stopped']);
    T::same(false, $d['ok']);
    T::true(isset($r->box->messages[5]), 'the message another client marked is untouched');
    T::true(isset($r->box->messages[3]) && isset($r->box->messages[4]));
    T::same(['move 1 INBOX.CleanupReview', 'move 2 INBOX.CleanupReview'], $r->box->calls);
});

T::test('batch move: copied but not removed is never reported as moved', static function () use ($status, $rig, $post): void {
    $r = $rig();
    $r->box->moveErrors[2] = new ApiError(409, 'move_incomplete', 'copied, not removed');
    $d = $status(200, null, $post($r));
    T::same([[1], [2, 3]], [$d['moved'], $d['failed']]);
    T::same([['uid' => 2, 'reason' => 'move_incomplete'], ['uid' => 3, 'reason' => 'not_attempted_move_incomplete']], $d['failures']);
    T::true(isset($r->box->messages[2]), 'still in the source');
});

T::test('batch move: only UIDs confirmed gone from the source count as moved', static function () use ($status, $rig, $post): void {
    $r = $rig();
    $r->box->stuck = [2];       // the server said OK but the message is still there
    $d = $status(200, null, $post($r));
    T::same([[1, 3], [2]], [$d['moved'], $d['failed']]);
    T::same([['uid' => 2, 'reason' => 'still_in_source']], $d['failures']);
    T::same(false, $d['complete']);
    T::same(null, $d['stopped'], 'the batch carried on');
    // the check itself fails: nothing can be confirmed
    $r2 = $rig();
    $r2->box->overviewError = new ApiError(502, 'mailbox_error', 'x');
    $r2->box->overviewFailsAt = 2;      // 1 = existence check, 2 = verification
    $d = $status(200, null, $post($r2));
    T::same([[], [1, 2, 3]], [$d['moved'], $d['failed']]);
    T::same(['unverified', 'unverified', 'unverified'], array_column($d['failures'], 'reason'));
});

T::test('batch move: the list cache is dropped after a batch', static function () use ($status, $rig, $post): void {
    $r = $rig();
    $first = $r->get('/v1/messages', ['account' => 'one']);
    T::same(3, count($first->data['content']['messages']));
    T::same(true, $r->get('/v1/messages', ['account' => 'one'])->data['metadata']['cached']);
    $status(200, null, $post($r, ['uids' => [1, 2]]));
    $after = $r->get('/v1/messages', ['account' => 'one']);
    T::same([false, 1], [$after->data['metadata']['cached'], count($after->data['content']['messages'])]);
});

T::test('no endpoint can delete or expunge', static function () use ($status, $rig): void {
    $r = $rig([], ['list', 'move', 'seen', 'flag']);
    foreach (['/v1/message/delete', '/v1/message/expunge', '/v1/expunge', '/v1/delete', '/v1/folders/create', '/v1/folder'] as $p) {
        $status(404, 'not_found', $r->post($p, ['account' => 'one']), $p);
    }
    $status(400, 'invalid_parameter', $r->post('/v1/message/flags', ['account' => 'one', 'uid' => 1, 'uidvalidity' => 777, 'deleted' => true]));
    $status(400, 'invalid_parameter', $r->post('/v1/message/move', ['account' => 'one', 'uids' => [1], 'uidvalidity' => 777, 'to' => 'INBOX.Archive', 'expunge' => true]));
    $status(400, 'invalid_parameter', $r->post('/v1/message/move', ['account' => 'one', 'uids' => [1], 'uidvalidity' => 777, 'to' => 'INBOX.Archive', 'create' => true]));
    T::same([], $r->box->calls);
});
