<?php

namespace App\Modules\Design;

use App\Modules\Writing\Tidy;
use App\Support\Words;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Text;
use Normalizer;

/**
 * The code of one small tool, looked through before it is kept. What really holds a tool
 * is the box of the browser in which it runs: no cookies, no requests, no way to another
 * site. Here we refuse what has no business in a tool, above all asking a buyer for
 * something that a stranger could misuse.
 */
final readonly class ToolCode
{
    public const MOST = 40 * 1024;

    /** What may stand in a tool. */
    public const TAGS = [
        'div', 'span', 'p', 'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'button', 'label', 'input', 'select', 'optgroup', 'option', 'fieldset', 'legend', 'output',
        'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'strong', 'em', 'b', 'i', 'small', 'br', 'hr', 'section', 'header', 'h1', 'details', 'summary', 'progress', 'meter',
    ];

    private const OUTSIDE = ['a', 'area', 'link', 'meta', 'base', 'iframe', 'frame', 'object', 'embed', 'img', 'picture', 'source', 'video', 'audio', 'track', 'form'];

    /** Fields in which nobody can write a text. */
    private const FIELDS = ['number', 'range', 'radio', 'checkbox', 'date'];

    private const MARKS = '/^(?:class|id|for|type|name|value|min|max|step|checked|selected|disabled|hidden|multiple|label|role|tabindex|lang|dir|title|colspan|rowspan|scope|open|start|inputmode|placeholder|style|low|high|optimum|(?:aria|data)-[a-z0-9-]+)$/D';

    /** They do no harm and mean nothing where nothing is sent. */
    private const IDLE = ['required', 'autocomplete', 'autofocus', 'novalidate'];

    /** Bangla digits are often taken out of such a text. It is no number of a phone. */
    private const DIGITS = ['0123456789', '০১২৩৪৫৬৭৮৯'];

    /** What a buyer must never be asked for in a tool. */
    private const PRIVATE = '/(?:ফোন|মোবাইল|হোয়াটসঅ্যাপ|বিকাশ|নগদ|রকেট|phone|mobile|cell|whats ?app|bkash|nagad|rocket|contact)(?:ের|র)?[ -]?(?:নম্বর|নাম্বার|নং|number|no\b|num\b)'
        .'|পাসওয়ার্ড|password|passcode|\botp\b|ওটিপি|পিন ?(?:কোড|নম্বর|নাম্বার)|pin ?(?:code|number)|\bcvv\b|(?:কার্ড|card)(?:ের)? ?(?:নম্বর|নাম্বার|number|no\b)'
        .'|ই-?মেইল|\be-?mail\b|ঠিকানা|\baddress\b|এনআইডি|\bnid\b|আপনার নাম|your name|full name/iu';

    /**
     * What the field for a number must not be called. It is the only one in which somebody could type a phone number,
     * and a label says it in one word. The price or the size of a phone is something else.
     */
    private const FIELD = '/(?:ফোন|মোবাইল|হোয়াটসঅ্যাপ|বিকাশ|\b(?:tele)?phone|\bmobile|whats ?app|bkash|nagad|\bcell\b|\btel\b|\bcontact)(?![\p{L}\p{M}]* ?(?:দাম|মূল্য|মডেল|সাইজ|price|model|cover|case|size|screen|budget|length|width|height|count|lens|বাজেট))'
        .'|আপনার (?:নম্বর|নাম্বার)|your (?:number|no\b)(?! of\b)|পিন(?![\p{L}\p{M}])|\bpin\b|একাউন্ট|অ্যাকাউন্ট|\baccount|verification|ভেরিফিকেশন|\btrx|\bcvc\b|(?:credit|debit) card|card expiry|passport|গোপন ?(?:নম্বর|নাম্বার|কোড)|(?:হিসাব|লেনদেন)(?:ের)? ?(?:নম্বর|নাম্বার|নং)|পরিচয়পত্র|national id'
        .'|ই[ -]?মে(?:ই)?ল|\be ?mail|(?:বাড়ি|বাসা)(?:র)? (?:নম্বর|নাম্বার|নং)|house n/iu';

    private const CSS_OUT = '/url\s*\(|@import|@font-face|image-set|src\s*\(|[\\\\<]/i';

    /** Ways out of the box, and ways to hide one. The box blocks them too, so a tool with these would not work. */
    private const SCRIPT_OUT = '~\b(?:fetch|XMLHttpRequest|WebSocket\w*|WebTransport|EventSource|sendBeacon|navigator|location|postMessage|parent|opener|frames|frameElement|localStorage|sessionStorage|indexedDB|caches|cookieStore|Worker|SharedWorker|history|PaymentRequest|Notification|import|eval|Function|atob|srcdoc|defaultView|Reflect|Proxy)\b'
        // A class of the tool may have one. Reached from something else it makes code out of a text.
        .'|(?<![};{])\bconstructor\b|\bconstructor\b(?!\([\w$,=]*\)\{)'
        .'|\w*RTC\w+|fromC(?:har|odePoint)\w*|__\w+|\.(?:cookie|src|href|srcset|action)\b|\bopen\(|\b(?:window|self|globalThis)\.top\b|\btop\.'
        .'|\b(?:window|self|globalThis|document|this)\[~';

    /** Addresses in its texts, and signs written as numbers, which nobody can read. */
    private const TEXT_OUT = '~^\s*(?://|(?:data|blob|javascript|mailto|tel|sms|https?|wss?):)|://~i';

    /** Code written into the page as text goes past every look at it. Windows with a question do not open in the box. */
    private const SCRIPT_BAD = '~innerHTML|outerHTML|insertAdjacentHTML|setHTML|DOMParser|createContextualFragment|document\.write|createElementNS|execCommand|scrollIntoView|\b(?:alert|confirm|prompt)\('
        // Never comes to an end, and on some phones the page of the shop stands still with it.
        .'|\bwhile\((?:true|1|!0)\)|\bfor\(;;~';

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
        $texts = self::script($script);
        [$html, $words] = self::html($html);
        self::must($words !== '', 'tool_empty');
        // Words can also come out of the style (content).
        self::words($words, $said);
        self::words(implode("\n|\n", [...self::quoted($css), ...$texts]), $said);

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
        self::fields($body);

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
        foreach (self::IDLE as $name) {
            $one->removeAttribute($name);
        }
        foreach ($one->attributes as $mark) {
            $name = strtolower($mark->name);
            self::must($name !== 'contenteditable', 'tool_asks');
            // The box runs one script and nothing that stands in a mark.
            self::must(! str_starts_with($name, 'on'), 'tool_broken');
            if ($name === 'style') {
                self::css($mark->value);
                array_push($words, ...self::quoted($mark->value));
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

    /** Each field for a number, with everything that says what belongs in it. */
    private static function fields(Element $body): void
    {
        foreach ($body->querySelectorAll('input[type=number]') as $field) {
            $names = [$field->closest('label')?->textContent, $field->closest('fieldset')?->querySelector('legend')?->textContent, $field->previousElementSibling?->textContent];
            foreach ($body->querySelectorAll('label[for]') as $label) {
                $label->getAttribute('for') === $field->id && $names[] = $label->textContent;
            }
            foreach (['id', 'name', 'placeholder', 'title', 'aria-label'] as $mark) {
                // "yourPhone_no" as "your Phone no"
                $names[] = preg_replace('/(?<=[a-z])(?=[A-Z])|[_-]/', ' ', (string) $field->getAttribute($mark));
            }
            self::must(! self::says(self::FIELD, implode(' | ', array_filter($names))), 'tool_asks');
        }
    }

    /** Everything in a kept tool that somebody reads, and nothing that only stands in its code. */
    public static function seen(string $html, string $script): string
    {
        try {
            return strip_tags($html)."\n".implode("\n", (new ToolScript($script))->texts);
        } catch (DesignRefused) {
            // It was kept when less was looked at.
            return '';
        }
    }

    /** @return list<string> the texts in it */
    private static function script(string $script): array
    {
        self::must(preg_match('~</|<!--|-->~', $script) === 0, 'tool_broken');
        self::must(preg_match('~\\\\[xu0-9]~', $script) === 0, 'tool_reaches');
        ['code' => $code, 'texts' => $texts] = get_object_vars(new ToolScript($script));
        self::must(preg_match(self::SCRIPT_OUT, $code) === 0, 'tool_reaches');
        self::must(preg_match(self::SCRIPT_BAD, $code) === 0, 'tool_broken');
        foreach ($texts as $text) {
            self::must(preg_match(self::TEXT_OUT, $text) === 0, 'tool_reaches');
        }
        // Every field stands in the page, where it was looked at.
        self::must(preg_match('/contenteditable|designMode|(?:\.type|\["type"\])=(?!=|"(?:button|submit|reset)"(?:[;}]|$))/i', $code) === 0, 'tool_asks');
        $may = implode('|', array_diff(self::TAGS, ['input']));
        self::must(preg_match("/createElement(?!\\((?:[^()\",]*\\?\"(?:$may)\":)?\"(?:$may)\"\\))/", $code) === 0, 'tool_asks');
        self::must(preg_match('/setAttribute(?!\("(?:aria-[a-z]+|data-[a-z-]+|class|hidden|role|title|value|max|disabled)"|\("type","(?:button|submit|reset)"\))/', $code) === 0, 'tool_broken');

        return array_values(array_diff($texts, self::DIGITS));
    }

    /** @return list<string> what stands between quotes in a style, where no quote can be hidden */
    private static function quoted(string $css): array
    {
        $done = preg_match_all('/"([^"]*+)"|\'([^\']*+)\'/', $css, $found, PREG_SET_ORDER);
        self::must($done !== false, 'tool_broken');
        $all = array_map(fn (array $one): string => (string) end($one), $found);

        // content: "a" "b" is shown as "ab".
        return $all === [] ? [] : [...$all, implode('', $all)];
    }

    private static function words(string $words, string $said): void
    {
        // Signs that turn the direction, so that somebody reads another thing than we do.
        self::must(preg_match('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $words) === 0, 'tool_broken');
        // "#answer" finds a part of the page and is no hashtag. "<36" is a size and no mark.
        $words = strtr($words, ['#' => ' ', '<' => ' ', '>' => ' ']);
        self::must(! self::says(self::PRIVATE, $words) && preg_match('/\bPIN\b/', $words) === 0, 'tool_asks');
        $ours = Tidy::text(e($words), self::MOST, $said);
        self::must(self::letters($ours) === self::letters($words), 'tool_reaches');
        self::must(self::letters(Tidy::withoutClaims($ours)) === self::letters($ours), 'unproved');
    }

    /** Bangla has letters that can be written in two ways, and there are signs that nobody sees. */
    private static function says(string $what, string $words): bool
    {
        $words = preg_replace(['/\p{Cf}+/u', '/\s+/u'], ['', ' '], (string) Normalizer::normalize($words));
        $said = $words === null ? false : preg_match((string) preg_replace('/\p{Cf}+/u', '', (string) Normalizer::normalize($what)), $words);
        self::must($said !== false, 'tool_broken');

        return $said === 1;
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
