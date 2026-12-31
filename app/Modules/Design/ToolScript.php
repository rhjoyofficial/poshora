<?php

namespace App\Modules\Design;

/**
 * Takes the script of a tool apart: what is code, and which texts stand in it. Remarks go.
 * 'a' + "b" and `a${'b'}` count as "ab". It does not understand the code; it only knows where
 * a text begins and where it ends, also after a pattern or a remark with a quote in it.
 */
final class ToolScript
{
    /** A text that is one plain word may be the name of something, so it stays in the code. */
    private const WORD = '/^[\w#.-]{0,40}$/D';

    /** After these a stroke begins a pattern. Not after a word that is only the name of a part: "x.in". */
    private const BEGINS = '~^(?:[(,=:\[!&|?{;+\-*/%\~^<>]|\.{3}|return|typeof|instanceof|case|in|delete|void|throw|new|else|extends|default)$~D';

    /** After these it can be both. */
    private const UNSURE = ['}', '++', '--', 'of', 'do', 'await', 'yield', 'break', 'continue', 'debugger', 'let', 'static', 'get', 'set', 'async'];

    /** A number as the language writes it: the dot after 0x1, 1n or 1e5 is no part of it, and one like 07 is not read. The rest is a word, a sign, or nothing we read. */
    private const PIECE = '~\G(?:0[xXbBoO]\w++|(?!0[\d_])(?:\d[\d_]*+(?:\.[\d_]*+)?|\.\d[\d_]*+)(?:[eE][+-]?\d[\d_]*+)?n?|#?[a-zA-Z_$][\w$]*+|\.{3}|\+\+|--|[\x21-\x2F\x3A-\x7E])~';

    /** Blanks as a browser knows them, also the ones that are not in ASCII, and remarks. */
    private const NOTHING = '~\G(?:(?:\s|\xC2\xA0|\xEF\xBB\xBF|\xE1\x9A\x80|\xE2\x80[\x80-\x8A\xAF]|\xE2\x81\x9F|\xE3\x80\x80)++|//[^\n]*+|/\*.*?\*/)~s';

    /** What finds a part of the page: "#sizes tr", "button.choice". It is no address, but its words are looked at. */
    private const SELECTOR = '(?:(?:%s)?+(?:[#.][\w-]+|\[[\w-]+(?:[~|^$*]?=["\']?[\w-]*["\']?)?\]|:[a-z-]+(?:\([\w+-]*\))?)*+)';

    private const PATTERN = '~\G/(?![*/])(?:[^\\\\/\[\n]++|\\\\.|\[(?:[^\]\\\\\n]++|\\\\.)*+\])++/[a-z]*+~';

    private const FINDS = ['querySelector', 'querySelectorAll', 'matches', 'closest'];

    /** @var list<array{bool, string, string}> whether it is a text, what it says, and the name of the call that finds a part of the page with it */
    private array $parts = [];

    private int $at = 0;

    /** @var list<bool> for each open bracket, whether it stands behind "if", "while", "for" or "with" */
    private array $brackets = [];

    /** Whether the bracket that closed last was one of these. After it a statement begins, after any other one a value has ended. */
    private bool $asked = false;

    /** Whether a new line began since the last piece. */
    private bool $newLine = false;

    public readonly string $code;

    /** @var list<string> what may come to be read */
    public readonly array $texts;

    /** @throws DesignRefused */
    public function __construct(private readonly string $script)
    {
        $this->walk(false);

        $code = '';
        foreach ($this->parts as [$isText, $part]) {
            if ($isText) {
                $part = '"'.(preg_match(self::WORD, $part) === 1 ? $part : '').'"';
            }
            $code .= (preg_match('/[\w$]$/D', $code) === 1 && preg_match('/^[\w$]/', $part) === 1 ? ' ' : '').$part;
        }
        $this->code = $code;

        $texts = [];
        $one = sprintf(self::SELECTOR, implode('|', ToolCode::TAGS));
        // A name that stands anywhere else than in such a call may mean something of the tool itself. Then its texts are texts.
        $sure = array_filter(self::FINDS, fn (string $name) => preg_match("/(?<!\\.)(?<![\\w$])$name(?![\\w$])|(?<![\\w$])$name(?![\\w$(])/", $code) === 0);
        foreach ($this->parts as [$isText, $part, $finds]) {
            if ($isText) {
                $texts[] = in_array($finds, $sure, true) && preg_match("/^$one(?:(?: ?[ >+~,] ?)$one)*+$/D", $part) === 1 ? strtr($part, '.#', '  ') : $part;
            }
        }
        $this->texts = $texts;
    }

    /** @param bool $inside whether this is code within a text: it ends with its bracket */
    private function walk(bool $inside): void
    {
        $open = 0;
        while ($this->at < strlen($this->script)) {
            $nothing = $this->next(self::NOTHING);
            if ($nothing !== null) {
                $this->newLine = $this->newLine || str_contains($nothing, "\n");

                continue;
            }
            $sign = $this->script[$this->at];
            if ($sign === '"' || $sign === "'") {
                $this->text(substr($this->next("~\\G$sign(?:[^$sign\\\\\\n]++|\\\\.)*+$sign~s") ?? throw new DesignRefused('tool_broken'), 1, -1));
            } elseif ($sign === '`') {
                $this->at++;
                $this->template();
            } elseif ($sign === '/' && ($pattern = $this->pattern()) !== null) {
                $this->code($pattern);
            } elseif ($sign === '}' && $inside && $open === 0) {
                $this->at++;

                return;
            } else {
                $open += ['{' => 1, '}' => -1][$sign] ?? 0;
                $this->code($this->next(self::PIECE) ?? throw new DesignRefused('tool_broken'));
            }
        }
        $inside && throw new DesignRefused('tool_broken');
    }

    private function template(): void
    {
        while (true) {
            $this->text($this->next('~\G(?:[^`\\\\$]++|\\\\.|\$(?!\{))*+~s') ?? '');
            $end = $this->next('~\G(?:`|\$\{)~');
            if ($end === '`') {
                return;
            }
            $end === null && throw new DesignRefused('tool_broken');
            $this->code('+');
            $this->code('(');
            $this->walk(true);
            $this->code(')');
            $this->code('+');
        }
    }

    private function pattern(): ?string
    {
        [$isText, $before] = $this->parts === [] ? [false, ';'] : $this->parts[count($this->parts) - 1];
        $isPart = ($this->parts[count($this->parts) - 2] ?? null) === [false, '.', ''] && ctype_alpha($before);
        $begins = ! $isText && ! $isPart && ($before === ')' ? $this->asked : preg_match(self::BEGINS, $before) === 1);
        // "let a" can end with its line, and then a pattern stands in the next one.
        $unsure = in_array($before, self::UNSURE, true) || $this->newLine && preg_match('/^#?[a-zA-Z_$]/', $before) === 1;
        if (! $begins && ($isText || $isPart || ! $unsure)) {
            return null;
        }
        $was = $this->at;
        $pattern = $this->next(self::PATTERN);
        if ($begins || $pattern === null) {
            return $pattern;
        }
        // Here it is most likely "divided by". It is read as that only if the rest of the script says the same either way.
        $end = $this->at;
        while ($this->next(self::NOTHING) !== null);
        $more = ($this->script[$this->at] ?? '') === '/' || str_contains(substr($this->script, $end, $this->at - $end), '/');
        $within = trim(substr($pattern, 1, (int) strrpos($pattern, '/') - 1));
        preg_match('~["\'`{}/]~', $within) === 0 && preg_match('~[\w$)\]]$~D', $within) === 1 && preg_match(self::BEGINS, (string) preg_replace('~^.*?(\w++)$~sD', '$1', $within)) === 0
            && ! $more || throw new DesignRefused('tool_broken');
        $this->at = $was;

        return null;
    }

    private function text(string $raw): void
    {
        $this->newLine = false;
        $text = (string) preg_replace_callback('/\\\\(.)/su', fn (array $one) => ['n' => "\n", 't' => ' ', 'r' => '', 'b' => '', 'f' => '', 'v' => '', "\n" => ''][$one[1]] ?? $one[1], $raw);
        [$first, $plus] = [$this->parts[count($this->parts) - 2] ?? null, end($this->parts)];
        if ($first !== null && $first[0] && $plus === [false, '+', '']) {
            array_pop($this->parts);
            $this->parts[count($this->parts) - 1][1] .= $text;

            return;
        }
        $finds = $plus === [false, '(', ''] && $first !== null && ! $first[0] && in_array($first[1], self::FINDS, true) && ($this->parts[count($this->parts) - 3] ?? null) === [false, '.', ''];
        $this->parts[] = [true, $text, $finds ? $first[1] : ''];
    }

    private function code(string $piece): void
    {
        $this->newLine = false;
        $many = count($this->parts);
        if ($piece === '(') {
            [$last, $first] = [$this->parts[$many - 1][1] ?? '', $this->parts[$many - 2] ?? null];
            $word = $many > 0 && ! $this->parts[$many - 1][0] && $first !== [false, '.', ''];
            $this->brackets[] = $word && (in_array($last, ['if', 'while', 'for', 'with'], true) || $last === 'await' && $first === [false, 'for', '']);
        } elseif ($piece === ')') {
            $this->asked = array_pop($this->brackets) ?? false;
        }
        // +('b') is 'b'.
        if ($piece === ')' && $many >= 3 && $this->parts[$many - 1][0] && $this->parts[$many - 2] === [false, '(', ''] && $this->parts[$many - 3] === [false, '+', '']) {
            $text = $this->parts[$many - 1][1];
            array_splice($this->parts, -2);
            $this->text(str_replace('\\', '\\\\', $text));

            return;
        }
        $this->parts[] = [false, $piece, ''];
    }

    private function next(string $what): ?string
    {
        $found = preg_match($what, $this->script, $one, 0, $this->at);
        $found === false && throw new DesignRefused('tool_broken');
        if ($found === 0) {
            return null;
        }
        $this->at += strlen($one[0]);

        return $one[0];
    }
}
