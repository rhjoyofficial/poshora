<?php

namespace App\Modules\Writing;

/** Five small tools as a writer would give them, so that tools can be tried without an account and without cost. */
final class PracticeTools
{
    private const WORDS = [
        'size' => 'সাইজ গাইড|সাইজ বের|size guide|size finder|size gaid', 'quiz' => 'কুইজ|quiz|kuiz', 'sum' => 'ক্যালকুলেটর|calculator|kalkuletor',
        'days' => 'কবে পৌঁছ|কবে পাব|কত দিনে|ডেলিভারির দিন|delivery (?:day|date)|kobe pabe', 'gift' => 'গিফট|উপহার|gift|upohar',
    ];

    /**
     * @param  string  $typed  what the seller typed, with Latin digits
     * @param  array<string, mixed>  $facts
     * @return array{title: string, html: string, css: string, script: string}|null
     */
    public static function for(string $low, string $typed, array $facts): ?array
    {
        $which = array_find_key(self::WORDS, fn (string $words) => preg_match("/$words/u", $low) === 1);
        $bn = preg_match('/\p{Bengali}/u', $low) === 1;
        preg_match_all('/(?<!\d)\d{1,2}(?= ?(?:দিন|days?|din))/iu', $typed, $numbers);

        return match ($which) {
            'size' => self::size($bn),
            'quiz' => self::quiz($bn),
            'sum' => self::sum($bn),
            'days' => self::days($bn, (int) ($numbers[0][0] ?? 2), (int) ($numbers[0][1] ?? 4)),
            'gift' => self::gift($bn, array_slice(array_column(is_array($facts['categories'] ?? null) ? $facts['categories'] : [], 'name'), 0, 6)),
            default => null,
        };
    }

    /** @return array{title: string, html: string, css: string, script: string} */
    private static function size(bool $bn): array
    {
        [$title, $label, $ask, $size, $chest, $small, $big] = $bn
            ? ['আপনার সাইজ কোনটি?', 'বুকের মাপ, ইঞ্চিতে', 'মাপ লিখলে সাইজ দেখাবে', 'সাইজ', 'বুক, ইঞ্চি', 'আমাদের সবচেয়ে ছোট সাইজ S', 'এই মাপে আমাদের সাইজ নেই']
            : ['Which size is yours?', 'Chest in inches', 'Type your measure to see the size', 'Size', 'Chest, inches', 'Our smallest size is S', 'We have no size for this measure'];
        $rows = implode('', array_map(fn (string $name, int $inches) => "<tr data-most=\"$inches\"><td>$name</td><td>$inches</td></tr>", ['S', 'M', 'L', 'XL', 'XXL'], [36, 38, 40, 42, 44]));

        return ['title' => $title, 'html' => <<<HTML
            <label for="chest">$label</label>
            <input type="number" id="chest" min="20" max="60" step="0.5" inputmode="decimal">
            <p><output id="answer" for="chest">$ask</output></p>
            <table><thead><tr><th scope="col">$size</th><th scope="col">$chest</th></tr></thead><tbody id="sizes">$rows</tbody></table>
            HTML, 'css' => 'tr.mine td { font-weight: 600; background: var(--tint); } td:first-child, th:first-child { padding-left: .75rem; }', 'script' => <<<JS
            const chest = document.getElementById('chest');
            const answer = document.getElementById('answer');
            const rows = [...document.querySelectorAll('#sizes tr')];
            chest.addEventListener('input', () => {
                const inches = Number(chest.value);
                const typed = chest.value !== '' && inches > 0;
                const mine = typed ? rows.find((row) => inches <= Number(row.dataset.most)) : undefined;
                rows.forEach((row) => row.classList.toggle('mine', row === mine));
                if (!typed) answer.textContent = '$ask';
                else if (!mine) answer.textContent = '$big';
                else answer.textContent = inches < 32 ? '$small' : '$size ' + mine.cells[0].textContent;
            });
            JS];
    }

    /** @return array{title: string, html: string, css: string, script: string} */
    private static function quiz(bool $bn): array
    {
        [$title, $asks, $next, $again, $ends] = $bn
            ? ['কোনটি আপনাকে মানাবে?', [['কোথায় পরবেন?', 'প্রতিদিন', 'অনুষ্ঠানে'], ['কেমন রং ভালো লাগে?', 'হালকা', 'গাঢ়'], ['কাপড় কেমন চাই?', 'নরম আর হালকা', 'ভারী আর জমকালো']], 'পরের প্রশ্ন', 'আবার শুরু', ['হালকা রঙের সুতি আপনার সঙ্গে যাবে।', 'দুই রকমই মানাবে। রং দেখে বেছে নিন।', 'গাঢ় রঙের জমকালো কাপড় দেখুন।']]
            : ['Which one suits you?', [['Where will you wear it?', 'Every day', 'At an event'], ['Which colours do you like?', 'Light', 'Deep'], ['What should the cloth be like?', 'Soft and light', 'Heavy and rich']], 'Next question', 'Start again', ['Cotton in a light colour goes well with you.', 'Both kinds suit you. Choose by the colour.', 'Look at the rich ones in deep colours.']];
        $html = '';
        foreach ($asks as $n => [$ask, $one, $two]) {
            $hidden = $n === 0 ? '' : ' hidden';
            $html .= "<fieldset$hidden><legend>$ask</legend><label><input type=\"radio\" name=\"q$n\" value=\"0\">$one</label><label><input type=\"radio\" name=\"q$n\" value=\"1\">$two</label></fieldset>";
        }
        [$soft, $both, $rich] = $ends;

        return ['title' => $title, 'html' => $html."<p id=\"end\" hidden><output id=\"answer\"></output></p><button type=\"button\" id=\"next\" disabled>$next</button>", 'css' => '', 'script' => <<<JS
            const parts = [...document.querySelectorAll('fieldset')];
            const next = document.getElementById('next');
            const end = document.getElementById('end');
            const ends = ['$soft', '$both', '$both', '$rich'];
            let at = 0;
            parts.forEach((part) => part.addEventListener('change', () => { next.disabled = false; }));
            next.addEventListener('click', () => {
                if (at === parts.length) {
                    document.querySelectorAll('input').forEach((field) => { field.checked = false; });
                    at = 0;
                } else {
                    at++;
                }
                const over = at === parts.length;
                parts.forEach((part, n) => { part.hidden = n !== at; });
                end.hidden = !over;
                next.disabled = !over;
                next.textContent = over ? '$again' : '$next';
                if (over) document.getElementById('answer').textContent = ends[document.querySelectorAll('input[value="1"]:checked').length];
            });
            JS];
    }

    /** @return array{title: string, html: string, css: string, script: string} */
    private static function sum(bool $bn): array
    {
        [$title, $price, $pieces, $less, $total, $saved] = $bn
            ? ['কত টাকা হবে?', 'একটির দাম, টাকা', 'কয়টি', 'ছাড়, শতাংশে', 'মোট', 'বাঁচবে']
            : ['What will it cost?', 'Price of one, taka', 'How many', 'Discount in percent', 'Total', 'You save'];

        return ['title' => $title, 'html' => <<<HTML
            <label for="price">$price</label><input type="number" id="price" min="0" max="1000000" inputmode="decimal">
            <label for="pieces">$pieces</label><input type="number" id="pieces" min="1" max="1000" value="1" inputmode="numeric">
            <label for="less">$less</label><input type="number" id="less" min="0" max="100" value="0" inputmode="decimal">
            <dl><div><dt>$total</dt><dd><output id="total">0</output></dd></div><div><dt>$saved</dt><dd id="saved">0</dd></div></dl>
            HTML, 'css' => 'dl { max-width: 22rem; } dl div { display: flex; justify-content: space-between; align-items: baseline; padding: .25rem 0; } dd { margin: 0; font-variant-numeric: tabular-nums; }', 'script' => <<<'JS'
            const field = (id) => document.getElementById(id);
            const read = (id, most) => Math.min(most, Math.max(0, Number(field(id).value) || 0));
            const show = (id, taka) => { field(id).textContent = taka.toLocaleString('en-IN', { maximumFractionDigits: 2 }); };
            const work = () => {
                const all = read('price', 1000000) * Math.floor(read('pieces', 1000));
                const off = all * read('less', 100) / 100;
                show('total', all - off);
                show('saved', off);
            };
            document.querySelectorAll('input').forEach((one) => one.addEventListener('input', work));
            JS];
    }

    /** @return array{title: string, html: string, css: string, script: string} */
    private static function days(bool $bn, int $near, int $far): array
    {
        [$title, $where, $dhaka, $outside, $when, $about] = $bn
            ? ['কবে হাতে পাবেন?', 'কোথায় পাঠাতে হবে?', 'ঢাকার ভেতরে', 'ঢাকার বাইরে', 'কবে অর্ডার করবেন?', 'আনুমানিক']
            : ['When will it arrive?', 'Where should it go?', 'Inside Dhaka', 'Outside Dhaka', 'When will you order?', 'About'];
        $language = $bn ? 'bn-BD-u-nu-latn' : 'en-GB';

        return ['title' => $title, 'html' => <<<HTML
            <fieldset><legend>$where</legend><label><input type="radio" name="where" value="$near" checked>$dhaka</label><label><input type="radio" name="where" value="$far">$outside</label></fieldset>
            <label for="day">$when</label><input type="date" id="day">
            <p>$about <output id="answer"></output></p>
            HTML, 'css' => '', 'script' => <<<JS
            const day = document.getElementById('day');
            const now = new Date();
            day.value = [now.getFullYear(), String(now.getMonth() + 1).padStart(2, '0'), String(now.getDate()).padStart(2, '0')].join('-');
            const work = () => {
                const from = new Date(day.value + 'T12:00:00');
                if (Number.isNaN(from.getTime())) return;
                from.setDate(from.getDate() + Number(document.querySelector('[name=where]:checked').value));
                document.getElementById('answer').textContent = from.toLocaleDateString('$language', { weekday: 'long', day: 'numeric', month: 'long' });
            };
            document.querySelectorAll('input').forEach((one) => one.addEventListener('input', work));
            work();
            JS];
    }

    /**
     * @param  array<mixed>  $groups
     * @return array{title: string, html: string, css: string, script: string}
     */
    private static function gift(bool $bn, array $groups): array
    {
        [$title, $who, $people, $much, $try, $upTo] = $bn
            ? ['কী উপহার দেবেন?', 'কার জন্য?', ['মা', 'বাবা', 'বন্ধু', 'ছোটদের'], 'কত টাকার মধ্যে?', 'এগুলো দেখতে পারেন', 'টাকা পর্যন্ত']
            : ['What gift to give?', 'Who is it for?', ['Mother', 'Father', 'A friend', 'A child'], 'How much, up to?', 'You could look at', 'taka at most'];
        $groups = array_values(array_filter($groups, is_string(...))) ?: ($bn ? ['নতুন আসা পণ্য'] : ['The newest goods']);
        $options = implode('', array_map(fn (int $n, string $one) => "<option value=\"$n\">$one</option>", array_keys($people), $people));
        $list = implode('', array_map(fn (string $one) => '<li hidden>'.e($one).'</li>', $groups));

        return ['title' => $title, 'html' => <<<HTML
            <label for="who">$who</label><select id="who">$options</select>
            <label for="much">$much</label><input type="range" id="much" min="500" max="5000" step="500" value="1500"><p><output id="taka" for="much"></output></p>
            <h3>$try</h3><ul id="list">$list</ul>
            HTML, 'css' => '', 'script' => <<<JS
            const who = document.getElementById('who');
            const much = document.getElementById('much');
            const items = [...document.querySelectorAll('#list li')];
            const work = () => {
                document.getElementById('taka').textContent = Number(much.value).toLocaleString('en-IN') + ' $upTo';
                const first = Number(who.value) + Number(much.value) / 500;
                items.forEach((item, n) => { item.hidden = items.length > 2 && (n + first) % items.length > 1; });
            };
            [who, much].forEach((one) => one.addEventListener('input', work));
            work();
            JS];
    }
}
