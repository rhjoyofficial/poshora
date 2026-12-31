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

    /** After these a stroke begins a pattern. After a bracket it can be both. */
    private const BEGINS = '/^(?:[(,=:\[!&|?{;+\-*%~^<>]|return|typeof|case|in|of|delete|void|throw|new|else|do)$/D';

    private const PATTERN = '~\G/(?![*/])(?:[^\\\\/\[\n]++|\\\\.|\[(?:[^\]\\\\\n]++|\\\\.)*+\])++/[a-z]*+~';

    /** @var list<array{bool, string}> whether it is a text, and what it says */
    private array $parts = [];

    /** @var list<string> */
    private array $selectors = [];

    private int $at = 0;

    public readonly string $code;

    /** @var list<string> what may come to be read */
    public readonly array $texts;

    /** @throws DesignRefused */
    public function __construct(private readonly string $script)
    {
        $this->walk(false);

        $code = '';
        $texts = [];
        foreach ($this->parts as [$isText, $part]) {
            if ($isText) {
                $texts[] = $part;
                $part = '"'.(preg_match(self::WORD, $part) === 1 ? $part : '').'"';
            }
            $code .= (preg_match('/[\w$]$/D', $code) === 1 && preg_match('/^[\w$]/', $part) === 1 ? ' ' : '').$part;
        }
        $this->code = $code;
        // What only finds a part of the page is never read by anybody.
        $this->texts = array_values(array_diff($texts, $this->selectors));
    }

    /** @param bool $inside whether this is code within a text: it ends with its bracket */
    private function walk(bool $inside): void
    {
        $open = 0;
        while ($this->at < strlen($this->script)) {
            if ($this->next('~\G(?:\s++|//[^\n]*+|/\*.*?\*/)~s') !== null) {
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
                $this->code($this->next('~\G(?:[\w$]++|[\x80-\xff]++|.)~s') ?? throw new DesignRefused('tool_broken'));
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
        $before = $this->parts === [] ? ';' : end($this->parts);
        $before = is_array($before) ? ($before[0] ? '"' : $before[1]) : $before;
        $begins = preg_match(self::BEGINS, $before) === 1;
        if (! $begins && $before !== ')' && $before !== '}') {
            return null;
        }
        $was = $this->at;
        $pattern = $this->next(self::PATTERN);
        if ($begins || $pattern === null) {
            return $pattern;
        }
        // Here it is most likely "divided by". If a quote depends on it, we do not guess.
        preg_match('/["\'`]/', $pattern) === 1 && throw new DesignRefused('tool_broken');
        $this->at = $was;

        return null;
    }

    private function text(string $raw): void
    {
        $text = (string) preg_replace_callback('/\\\\(.)/su', fn (array $one) => ['n' => "\n", 't' => ' ', 'r' => '', 'b' => '', 'f' => '', 'v' => '', "\n" => ''][$one[1]] ?? $one[1], $raw);
        [$first, $plus] = [$this->parts[count($this->parts) - 2] ?? null, end($this->parts)];
        if ($first !== null && $first[0] && $plus === [false, '+']) {
            array_pop($this->parts);
            $this->parts[count($this->parts) - 1][1] .= $text;

            return;
        }
        if ($plus === [false, '('] && $first !== null && in_array($first[1], ['querySelector', 'querySelectorAll', 'matches', 'closest'], true)) {
            $this->selectors[] = $text;
        }
        $this->parts[] = [true, $text];
    }

    private function code(string $piece): void
    {
        $many = count($this->parts);
        // +('b') is 'b'.
        if ($piece === ')' && $many >= 3 && $this->parts[$many - 1][0] && $this->parts[$many - 2] === [false, '('] && $this->parts[$many - 3] === [false, '+']) {
            $text = $this->parts[$many - 1][1];
            array_splice($this->parts, -2);
            $this->text(str_replace('\\', '\\\\', $text));

            return;
        }
        $this->parts[] = [false, $piece];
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
