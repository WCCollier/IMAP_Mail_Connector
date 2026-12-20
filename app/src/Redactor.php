<?php
declare(strict_types=1);

namespace MailApi;

/**
 * Best-effort removal of one-time codes and password-reset or magic links. Two levels:
 *  - the message looks like a code or sign-in mail: every possible code in every field goes;
 *  - it only mentions a "code" somewhere: possible codes close to that word go.
 * It prefers to redact too much. It is a heuristic and guarantees nothing.
 */
final class Redactor
{
    public int $codes = 0;
    public int $links = 0;

    /** Wording of code mails: English, French, German, Spanish, Italian, Portuguese, Dutch. */
    // In all patterns here, every repeat has an upper limit. Open-ended ones take quadratic time on
    // hostile text (tests/WorstCaseTest.php).
    private const CODE_MAIL = '/one[- ]?time|\botp\b|pass ?code|2fa\b|two[- ]factor|2-step|\bmfa\b|temporary password'
        . '|\bverif\w{0,12}.{0,30}\bcode|\bcode\b.{0,30}\bverif|(?:security|access|log[- ]?in|sign[- ]?in|confirmation|auth\w{0,12}|activation|reset|pin) ?code|your (?!(?:\w{1,20} ){0,2}(?:promo\w{0,10}|discount|coupon|voucher|gift|zip|postal|source|qr|referral) )(?:\w{1,20} ){0,3}code\b|\bcode (?:is|below)\b'
        . '|code (?:de |d\')?(?:v[ée]rification|s[ée]curit[ée]|confirmation|connexion|validation|acc[èe]s|unique|[àa] usage unique)|votre (?:\w{1,20} ){0,2}code\b|mot de passe (?:unique|temporaire|[àa] usage unique)'
        . '|(?:best[äa]tigungs|sicherheits|verifizierungs|anmelde|einmal|zugangs|login|aktivierungs|freischalt|zugriffs)[- ]?(?:code|kennwort|passwort|pin)|(?:ihr|dein) (?:\w{1,30}[- ]){0,2}code\b|(?-i:\bm?TAN\b)'
        . '|c[oó]digo (?:de |[úu]nico)|tu c[oó]digo|(?:o )?seu c[oó]digo|codice (?:di |monouso)|(?:verificatie|beveiligings|inlog|bevestigings)code'
        // "Enter 482913 to sign in". Years do not count: "(c) 2026 ... Log in" is an ordinary footer.
        . '|\b(?!20[0-4]\d\b)\d{4,8}\s{1,9}(?:to|for|pour|um|para|per)\b.{0,40}(?:sign|log)(?:ging|ing)?[- ]?in\b'
        . '|(?:sign|log)(?:ging|ing)?[- ]?in (?:with|using|by|code)\b.{0,40}\b(?!20[0-4]\d\b)\d{4,8}\b'
        . '|\b(?:enter|type|saisissez|entrez|geben sie|introduce|inserisci)\b.{0,40}\b(?!20[0-4]\d\b)\d{4,8}\b/isu';
    private const LINK_MAIL = '/(?:reset|forgot|change|new|set)\b.{0,40}password|password.{0,40}(?:reset|change)|(?:sign|log)[- ]?in link|magic link|one[- ]time link'
        . '|(?:verify|confirm|activate) (?:your|this)|recover (?:your )?account|click.{0,30}(?:sign|log) ?in'
        . '|r[ée]initialis|mot de passe|lien de connexion|confirmez votre|activez votre|(?:passwort|kennwort).{0,40}(?:zur[üu]ck|[äa]nder|vergessen)|zur[üu]cksetz|anmeldelink|best[äa]tigen sie'
        . '|restablec|contrase[ñn]a|reimposta|redefin\w{1,12} .{0,20}senha|wachtwoord/isu';
    private const CODE_WORD = '/\bcodes?\b|code\b|\bpin\b|\botp\b|passwor[dt]|c[oó]digo|codice|(?-i:\bTAN\b)/i';
    private const LINK_WORDS = '/reset|passw|pwd|verif|confirm|magic|activat|one-?time|otp|sign-?in|log-?in|auth|token|recover|unlock|invit|session|\bcode=/i';
    private const LINK_HARMLESS = '~^/?$|^/[^?#]*(?:privacy|terms|legal|imprint|impressum|help|support|contact|about|unsubscribe|preferences)[^?#]*$~i';

    /** Anything that could be a code: digits (grouped or spaced), or letters mixed with digits. */
    private const CANDIDATE = '/(?<![\p{L}\p{N}_$€£@])(?:'
        . '(?:\d[ \t]){3,9}\d'
        . '|(?:[A-Za-z]{1,3}-)?\d{2,4}(?:[ .\x{2013}-]\d{2,4}){1,3}'
        . '|(?:[A-Za-z]{1,3}-)?\d{4,10}'
        . '|(?=[A-Za-z0-9-]{0,64}\d)(?=[A-Za-z0-9-]{0,64}[A-Za-z])[A-Za-z0-9]{3,16}(?:-[A-Za-z0-9]{2,8}){0,5}'
        . ')(?![\p{L}\p{N}_%]|[\w.+-]{0,64}@)/u';
    /** "code is WXKQPZ", "code: word-word-word": whatever follows, letters only included. */
    private const AFTER_WORD = '/((?i:code|passcode|otp|pin|passwor[dt]|c[oó]digo|codice)(?:\s{1,9}(?i:is|est|ist|es|[èe]|lautet|here|below)\b)?\s{0,9}[:=\x{2013}-]?\s{0,9}["\'«»*]{0,4})'
        . '([A-Z]{4,12}|[A-Za-z]{1,20}(?:-[A-Za-z]{1,20}){1,5}|(?<=[:=]\s)[a-z]{4,10}(?=[."\'\s]{0,9}(?:\n|$))|(?<=is |est |ist )[a-z]{4,10}(?=[."\'\s]{0,9}(?:\n|$)))(?![\p{L}\p{N}_-])/u';
    private const ALONE = '/(?<=^|\n)([ \t]{0,40})([A-Z]{4,10}|[a-z]{1,20}(?:-[a-z]{1,20}){2,5})(?=[ \t]{0,40}(?:\n|$))/';

    private readonly bool $codeMail;
    private readonly bool $linkMail;

    /**
     * @param string[] $texts every text of the message, used to detect what kind of mail it is
     * @param bool $complete false when the body is not known (lists): then subjects are treated with more suspicion
     */
    public function __construct(array $texts, private readonly bool $complete = true)
    {
        $all = implode("\n", $texts);
        $this->codeMail = preg_match(self::CODE_MAIL, $all) !== 0;         // false (an error) counts as a match
        $this->linkMail = $this->codeMail || preg_match(self::LINK_MAIL, $all) !== 0;
    }

    /** For subjects: as apply(), plus unexplained numbers when the body is unknown. */
    public function subject(string $s): string
    {
        $s = $this->apply($s);
        if ($this->complete || $this->codeMail) {
            return $s;
        }
        // The body may say "your code is in the subject". Keep years, and numbers that are named.
        $re = '/(?<![\p{L}\p{N}_$€£.,-])(?:\d{3}[ -]\d{3}|\d{4,8}|(?=[A-Z0-9]*\d)(?=[A-Z0-9]*[A-Z])[A-Z0-9]{6,8})(?![\p{L}\p{N}_%-]|[.,]\d)/u';
        $s = $this->replace($re, $s, static function (string $hit, string $before): bool {
            return preg_match('/^20[0-4]\d$/D', $hit) !== 1
                && preg_match('/(?:invoice|order|ticket|case|issue|ref(?:erence)?|no|nr|number|po|job|quote|bill|receipt|rechnung|bestellung|facture|commande|room|#)[\s.:#-]*$/iD', $before) !== 1;
        });
        return $s;
    }

    public function apply(string $text): string
    {
        // Set URLs aside so that the code patterns cannot cut them in half. U+E000 is a
        // private-use character; remove any the sender put there.
        $text = str_replace("\u{E000}", '', $text);
        $kept = [];
        $re = '~https?://[^\s<>"\]]+|(?<![\p{L}\p{N}@/._-])(?:[a-z0-9][a-z0-9-]{0,62}\.){1,10}[a-z]{2,24}/[^\s<>"\]]+~iu';
        $text = (string) preg_replace_callback($re, function (array $m) use (&$kept): string {
            $kept[] = $this->url($m[0]);
            return "\u{E000}" . strtr((string) (count($kept) - 1), '0123456789', 'abcdefghij') . "\u{E000}";
        }, $text);
        if ($this->codeMail) {
            $text = (string) preg_replace_callback(self::AFTER_WORD, fn (array $m): string => $m[1] . $this->code(), $text);
            $text = $this->replace(self::CANDIDATE, $text, static fn (): bool => true);
            $text = (string) preg_replace_callback(self::ALONE, fn (array $m): string => $m[1] . $this->code(), $text);
        } else {
            $text = $this->replace(self::CANDIDATE, $text, static fn (string $hit, string $before, string $after): bool
                => preg_match(self::CODE_WORD, $before . ' # ' . $after) === 1);
        }
        return (string) preg_replace_callback('/\x{E000}([a-j]+)\x{E000}/u',
            static fn (array $m): string => $kept[(int) strtr($m[1], 'abcdefghij', '0123456789')] ?? '', $text);
    }

    private function code(): string
    {
        $this->codes++;
        return 'REDACTED-CODE';
    }

    /** @param callable(string,string,string):bool $test receives the match and 40 bytes on each side */
    private function replace(string $re, string $text, callable $test): string
    {
        $out = '';
        $pos = 0;
        preg_match_all($re, $text, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as [$hit, $at]) {
            if ($test($hit, substr($text, max(0, $at - 40), min(40, $at)), substr($text, $at + strlen($hit), 40))) {
                $out .= substr($text, $pos, $at - $pos) . $this->code();
                $pos = $at + strlen($hit);
            }
        }
        return $out . substr($text, $pos);
    }

    public function url(string $url): string
    {
        $parts = parse_url(preg_match('~^https?://~i', $url) === 1 ? $url : 'https://' . $url);
        $rest = $parts === false ? $url : ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '')
            . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
        $word = preg_match(self::LINK_WORDS, $rest) === 1;
        $opaque = preg_match('/[A-Za-z0-9_-]{16,}/', $rest) === 1;
        $hasArgs = isset($parts['query']) || isset($parts['fragment']);
        $sensitive = $parts === false
            || ($word && ($hasArgs || $opaque || preg_match('~/[^/]*\d[^/]{5,}~', $rest) === 1))
            || ($this->linkMail && (strlen($rest) > 300 || preg_match(self::LINK_HARMLESS, $rest) !== 1));
        if (!$sensitive) {
            return $url;
        }
        $this->links++;
        $host = preg_match('/^[a-z0-9.-]+$/iD', (string) ($parts['host'] ?? '')) === 1 ? $parts['host'] : 'unknown';
        return 'REDACTED-LINK(' . $host . ')';
    }
}
