<?php

namespace App\Modules\Design;

use App\Modules\Writing\Tidy;
use App\Support\Words;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Text;

/**
 * The code of one small tool, looked through before it is kept. What really holds a tool
 * is the box of the browser in which it runs: no cookies, no requests, no way to another
 * site. Here we refuse what has no business in a tool, above all asking a buyer for
 * something that a stranger could misuse.
 */
final readonly class ToolCode
{
    public const MOST = 40 * 1024;

    private const TAGS = [
        'div', 'span', 'p', 'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'button', 'label', 'input', 'select', 'optgroup', 'option', 'fieldset', 'legend', 'output',
        'table', 'caption', 'thead', 'tbody', 'tr', 'th', 'td', 'strong', 'em', 'b', 'i', 'small', 'br', 'hr', 'section', 'details', 'summary', 'progress', 'meter',
    ];

    private const OUTSIDE = ['a', 'area', 'link', 'meta', 'base', 'iframe', 'frame', 'object', 'embed', 'img', 'picture', 'source', 'video', 'audio', 'track', 'form'];

    /** Fields in which nobody can write a text. */
    private const FIELDS = ['number', 'range', 'radio', 'checkbox', 'date'];

    private const MARKS = '/^(?:class|id|for|type|name|value|min|max|step|checked|selected|disabled|hidden|multiple|label|role|tabindex|lang|dir|title|colspan|rowspan|scope|open|start|inputmode|placeholder|style|low|high|optimum|(?:aria|data)-[a-z0-9-]+)$/D';

    /** What a buyer must never be asked for in a tool. */
    private const PRIVATE = '/(?:ফোন|মোবাইল|হোয়াটসঅ্যাপ|বিকাশ|নগদ|রকেট|phone|mobile|cell|whats ?app|bkash|nagad|rocket|contact)(?:ের|র)?[ -]?(?:নম্বর|নাম্বার|নং|number|no\b|num\b)'
        .'|পাসওয়ার্ড|password|passcode|\botp\b|ওটিপি|পিন ?(?:কোড|নম্বর|নাম্বার)|pin ?(?:code|number)|\bcvv\b|(?:কার্ড|card)(?:ের)? ?(?:নম্বর|নাম্বার|number|no\b)'
        .'|ই-?মেইল|\be-?mail\b|ঠিকানা|\baddress\b|এনআইডি|\bnid\b|আপনার নাম|your name|full name/iu';

    private const CSS_OUT = '/url\s*\(|@import|@font-face|image-set|src\s*\(|[\\\\<]/i';

    /** Ways out of the box, and ways to hide one. The box blocks them too, so a tool with these would not work. */
    private const SCRIPT_OUT = '~\b(?:fetch|XMLHttpRequest|WebSocket\w*|WebTransport|EventSource|sendBeacon|navigator|location|postMessage|parent|opener|frames|frameElement|localStorage|sessionStorage|indexedDB|caches|cookieStore|Worker|SharedWorker|history|PaymentRequest|Notification|import|eval|Function|constructor|atob|srcdoc|defaultView|Reflect|Proxy)\b'
        .'|\w*RTC\w+|fromC(?:har|odePoint)\w*|__\w+|\.\s*(?:cookie|src|href|srcset|action)\b|\bopen\s*\(|\b(?:window|self|globalThis)\s*\.\s*top\b|\btop\s*\.'
        .'|\b(?:window|self|globalThis|document|this)\s*\[|://|["\'`]\s*(?://|(?:data|blob|javascript|mailto|tel|sms|https?|wss?):)|\\\\[xu0-9]~';

    /** Code written into the page as text goes past every look at it. Windows with a question do not open in the box. */
    private const SCRIPT_BAD = '~innerHTML|outerHTML|insertAdjacentHTML|setHTML|DOMParser|createContextualFragment|document\s*\.\s*write|createElementNS|\b(?:alert|confirm|prompt)\s*\(|</|<!--~';

    private function __construct(public string $html, public string $css, public string $script) {}

    /**
     * @param  string  $said  what the seller typed: a number from there may stand in the tool
     *
     * @throws DesignRefused
     */
    public static function read(mixed $html, mixed $css, mixed $script, string $said): self
    {
        [$html, $css, $script] = array_map(fn (mixed $one): string => is_string($one ?? '') ? (string) $one : throw new DesignRefused('step'), [$html, $css, $script]);
        self::must(strlen($html) + strlen($css) + strlen($script) <= self::MOST, 'tool_heavy');
        [$html, $css, $script] = array_map(fn (string $one) => trim(Words::clean($one, true)), [$html, $css, $script]);

        self::css($css);
        self::script($script);
        [$html, $words] = self::html($html);
        self::must($words !== '', 'tool_empty');
        // Words can also come out of the style (content), and in parts that the script puts together.
        self::words($words."\n".self::strings($css)."\n".self::strings($script), $said);

        return new self($html, $css, $script);
    }

    public function sign(): string
    {
        return substr(hash('sha256', json_encode([$this->html, $this->css, $this->script], JSON_THROW_ON_ERROR)), 0, 32);
    }

    /** @return array{string, string} the page as a browser reads it, and its words */
    private static function html(string $html): array
    {
        $body = HTMLDocument::createFromString('<!DOCTYPE html><html><head></head><body>'.$html.'</body></html>', LIBXML_NOERROR)->body;
        self::must($body !== null, 'tool_broken');
        $words = [];
        $look = function (Element $in) use (&$look, &$words): void {
            foreach (iterator_to_array($in->childNodes) as $node) {
                if ($node instanceof Text) {
                    $words[] = trim((string) $node->textContent);
                } elseif ($node instanceof Element) {
                    array_push($words, ...self::element($node));
                    $look($node);
                } else {
                    // A remark of the writer.
                    $in->removeChild($node);
                }
            }
        };
        $look($body);

        return [trim($body->innerHTML), implode("\n", array_filter($words, fn (string $one) => $one !== ''))];
    }

    /** @return list<string> words that stand in its marks */
    private static function element(Element $one): array
    {
        $tag = strtolower($one->localName);
        self::must($tag !== 'textarea', 'tool_asks');
        self::must(! in_array($tag, self::OUTSIDE, true), 'tool_reaches');
        self::must(in_array($tag, self::TAGS, true), 'tool_broken');
        self::must($tag !== 'input' || in_array(strtolower((string) $one->getAttribute('type')), self::FIELDS, true), 'tool_asks');

        $words = [];
        foreach ($one->attributes as $mark) {
            $name = strtolower($mark->name);
            self::must($name !== 'contenteditable', 'tool_asks');
            // The box runs one script and nothing that stands in a mark.
            self::must(! str_starts_with($name, 'on'), 'tool_broken');
            if ($name === 'style') {
                self::css($mark->value);
                $words[] = self::strings($mark->value);
            } else {
                self::must(preg_match(self::MARKS, $name) === 1, 'tool_broken');
                // Also the name of a field tells what it is for.
                $words[] = str_replace('_', ' ', $mark->value);
            }
        }

        return $words;
    }

    private static function css(string $css): void
    {
        self::must(preg_match(self::CSS_OUT, $css) === 0, 'tool_reaches');
    }

    private static function script(string $script): void
    {
        $script .= "\n".self::strings($script);
        self::must(preg_match(self::SCRIPT_OUT, $script) === 0, 'tool_reaches');
        self::must(preg_match(self::SCRIPT_BAD, $script) === 0, 'tool_broken');
        // Every field stands in the page, where it was looked at.
        self::must(preg_match('/contenteditable|designMode|\.\s*type\s*=(?!=)/i', $script) === 0, 'tool_asks');
        $may = implode('|', array_diff(self::TAGS, ['input']));
        self::must(preg_match("/createElement(?!\\s*\\(\\s*(['\"`])(?:$may)\\1\\s*\\))/", $script) === 0, 'tool_asks');
        self::must(preg_match('/setAttribute(?!\s*\(\s*([\'"`])(?:aria-[a-z]+|data-[a-z-]+|class|hidden|role|title|value|max|disabled)\1)/', $script) === 0, 'tool_broken');
    }

    /**
     * Everything that stands between quotes, because it may come to be read: each piece alone, and
     * 'a' + "b" once more as "ab". Whoever wants to hide a word finds other ways; then the box is what holds.
     */
    private static function strings(string $code): string
    {
        $done = preg_match_all('/"(?:[^"\\\\\n]++|\\\\.)*+"|\'(?:[^\'\\\\\n]++|\\\\.)*+\'|`(?:[^`\\\\]++|\\\\.)*+`/su', $code, $found, PREG_OFFSET_CAPTURE);
        self::must($done !== false, 'tool_broken');
        $alone = $joined = [];
        $end = null;
        foreach ($found[0] as [$piece, $at]) {
            $words = substr($piece, 1, -1);
            $alone[] = $words;
            if ($end !== null && trim(substr($code, $end, $at - $end)) === '+') {
                $joined[array_key_last($joined)] .= $words;
            } else {
                $joined[] = $words;
            }
            $end = $at + strlen($piece);
        }

        // "#answer" finds a part of the page and is no hashtag.
        return str_replace('#', ' ', implode("\n", array_unique([...$alone, ...$joined])));
    }

    private static function words(string $words, string $said): void
    {
        self::must(preg_match(self::PRIVATE, $words) === 0 && preg_match('/\bPIN\b/', $words) === 0, 'tool_asks');
        $ours = Tidy::text(e($words), self::MOST, $said);
        self::must(self::letters($ours) === self::letters($words), 'tool_reaches');
        self::must(self::letters(Tidy::withoutClaims($ours)) === self::letters($ours), 'unproved');
    }

    private static function letters(string $text): int
    {
        return (int) preg_match_all('/[\p{L}\p{N}]/u', $text);
    }

    /** @phpstan-assert true $good */
    private static function must(bool $good, string $reason): void
    {
        if (! $good) {
            throw new DesignRefused($reason);
        }
    }
}
