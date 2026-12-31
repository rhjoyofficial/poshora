<?php

namespace Tests\Feature;

use App\Modules\Ads\Models\AdAccount;
use App\Modules\Design\Brief;
use App\Modules\Design\Design;
use App\Modules\Design\DesignRefused;
use App\Modules\Design\Jobs\WorkOnWish;
use App\Modules\Design\LiveDesign;
use App\Modules\Design\Models\Tool;
use App\Modules\Design\Models\Turn;
use App\Modules\Design\Tools;
use App\Modules\Domains\Models\Domain;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Writing\PracticeWriter;
use App\Modules\Writing\Writer;
use App\Support\Tenancy\Tenant;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** Small tools that somebody asked for in the chat, and the box they run in. */
final class ToolTest extends TestCase
{
    use DatabaseTransactions;

    private const HTML = '<label for="n">How many</label><input type="number" id="n"><p><output id="o"></output></p>';

    private Shop $mine;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([WorkOnWish::class]);
        $this->mine = $this->shop($owner = $this->person());
        $this->inShop(fn () => $this->mine->update(['status' => 'live']));
        $this->app->instance(Writer::class, new PracticeWriter);
        $this->actingAs($owner);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function inShop(callable $work): mixed
    {
        return app(Tenant::class)->run($this->mine, $work);
    }

    /** Says it, and lets the worker do it. */
    private function say(string $said): Turn
    {
        $seen = $this->inShop(fn () => Turn::withDraft()->id ?? 0);
        $this->post('/s/rongdhonu/look/say', ['seen' => $seen, 'said' => $said])->assertSessionHasNoErrors();
        $turn = $this->inShop(fn () => Turn::query()->orderByDesc('id')->firstOrFail());
        $member = $this->inShop(fn () => Member::query()->where('user_id', $turn->user_id)->firstOrFail());
        app(Tenant::class)->forget();
        $this->app->call([new WorkOnWish($this->mine->id, $turn->id, $member->id), 'handle']);

        return $this->inShop(fn () => Turn::query()->findOrFail($turn->id));
    }

    private function draft(): Design
    {
        return $this->inShop(fn () => Design::read((array) Turn::withDraft()?->draft));
    }

    /** @return array<string, mixed> */
    private function tool(): array
    {
        return array_find($this->draft()->sections, fn (array $one) => $one['kind'] === 'tool') ?? [];
    }

    private function live(): void
    {
        $this->inShop(fn () => app(LiveDesign::class)->publish((int) Turn::withDraft()?->id, 'Owner'));
    }

    /**
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function visit(string $path, ?string $host = null, array $headers = []): TestResponse
    {
        app(Tenant::class)->forget();

        return $this->away('http://'.($host ?? $this->mine->address()).$path, $headers);
    }

    /**
     * Out to a page of a shop and home again: what is asked next goes to the admin.
     *
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function away(string $address, array $headers = []): TestResponse
    {
        $answer = $this->get($address, $headers);
        app('url')->setRequest(Request::create((string) config('app.url')));

        return $answer;
    }

    /** @param array<string, mixed> $code */
    private function keep(array $code, string $said = ''): string
    {
        return $this->inShop(function () use ($code, $said): string {
            $tools = app(Tools::class);

            return $tools->keep($tools->read($code + ['html' => self::HTML, 'css' => '', 'script' => ''], $said));
        });
    }

    /** @return array<string, array{string, string}> */
    public static function wishes(): array
    {
        return [
            'size guide' => ['একটা সাইজ গাইড বানিয়ে দিন', 'type="number"'], 'quiz' => ['Make a small quiz for buyers', 'type="radio"'],
            'calculator' => ['দামের ক্যালকুলেটর চাই', 'id="pieces"'], 'delivery days' => ['ঢাকায় 1 দিন, বাইরে 3 দিন, কবে পাবে দেখান', 'value="3"'],
            'gift finder' => ['Add a gift finder', '<select id="who">'],
        ];
    }

    #[DataProvider('wishes')]
    public function test_the_five_tools_come_from_the_chat_into_the_draft_and_then_to_buyers(string $said, string $has): void
    {
        $turn = $this->say($said);
        $this->assertSame(['done', 'section_add', 'tool'], [$turn->state, $turn->answer[0]['say'], $turn->answer[0]['with']['kind'] ?? null]);
        $section = $this->tool();
        $this->visit('/')->assertOk()->assertDontSee('data-tool', false);

        $this->live();
        $page = $this->visit('/')->assertOk()->assertSee('data-tool', false)->assertSee($section['title'])->assertSee('sandbox="allow-scripts"', false);
        $this->assertStringContainsString("frame-src http://{$this->mine->address()}/tool/;", $page->headers->get('Content-Security-Policy').';');
        $this->visit("/tool/{$section['tool']}")->assertOk()->assertSee($has, false);
    }

    public function test_the_box_of_a_tool(): void
    {
        $sign = $this->keep([]);
        $answer = $this->visit("/tool/$sign?look=orchard&colour=a3271f", headers: ['Sec-Fetch-Dest' => 'iframe'])->assertOk()->assertSee('--brand: #a3271f', false)->assertHeaderMissing('X-Frame-Options')->assertHeader('Vary', 'Sec-Fetch-Dest, Cookie');
        $rules = (string) $answer->headers->get('Content-Security-Policy');
        foreach (['sandbox allow-scripts;', "default-src 'none'", "form-action 'none'", "frame-ancestors 'self'", "base-uri 'none'"] as $rule) {
            $this->assertStringContainsString($rule, $rules);
        }
        $this->assertStringNotContainsString('allow-same-origin', $rules);
        // One script and no other, so that a frame inside the box can run nothing of its own.
        $this->assertSame(1, preg_match("/script-src 'sha256-([^']+)';/", $rules, $hash));
        $this->assertSame(1, preg_match_all('~<script>(.*?)</script>~s', (string) $answer->getContent(), $scripts));
        $this->assertSame($hash[1] ?? '', base64_encode(hash('sha256', $scripts[1][0], true)));
        $this->assertStringContainsString('RTCPeerConnection', $scripts[1][0]);
        $this->assertSame([], $answer->headers->getCookies());

        // Not as a page of its own, not with something else in its address, and not in another shop.
        $this->visit("/tool/$sign", headers: ['Sec-Fetch-Dest' => 'document'])->assertForbidden();
        $this->visit("/tool/$sign?look=</style><script>&colour=red;x")->assertOk()->assertDontSee('</style><script>&', false)->assertDontSee('red;x', false);
        $this->visit('/tool/'.str_repeat('0', 32))->assertNotFound();
        $other = $this->shop($this->person('+8801712000099', 'Other'), 'other');
        app(Tenant::class)->run($other, fn () => $other->update(['status' => 'live']));
        $this->visit("/tool/$sign", $other->address())->assertNotFound();
        $this->visit('/tool-letters/bengali')->assertOk()->assertHeader('Access-Control-Allow-Origin', '*');
        $this->visit('/tool-letters/secret')->assertNotFound();
        // A page without a tool has no frame at all.
        $this->assertStringNotContainsString('frame-src', (string) $this->visit('/')->headers->get('Content-Security-Policy'));
    }

    public function test_an_ad_program_on_the_page_does_not_open_the_way_out_for_a_tool(): void
    {
        // Tag Manager only works on a domain of the shop itself.
        $own = 'www.rongdhonu.com';
        $this->inShop(fn () => Domain::query()->create(['host' => $own, 'state' => 'live', 'started_at' => now(), 'live_at' => now()]));
        $this->inShop(fn () => AdAccount::query()->create(['place' => 'google', 'code' => 'GTM-AB12CD3']));
        $this->assertStringContainsString('frame-src https:;', $this->visit('/', $own)->headers->get('Content-Security-Policy').';');
        $this->say('Add a small quiz');
        $this->live();
        $rules = $this->visit('/', $own)->assertSee('data-tool', false)->headers->get('Content-Security-Policy').';';
        $this->assertStringContainsString('googletagmanager.com', $rules);
        $this->assertMatchesRegularExpression('~frame-src https?://www\.rongdhonu\.com/tool/;~', $rules);
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function forbidden(): array
    {
        $script = fn (string $why, string ...$codes) => array_map(fn (string $code) => [$why, ['script' => $code]], $codes);
        $html = fn (string $why, string ...$codes) => array_map(fn (string $code) => [$why, ['html' => self::HTML.$code]], $codes);
        $all = [
            ...$html('tool_asks', '<input id="x">', '<input type="tel">', '<input type="password">', '<INPUT TYPE=Text>', '<textarea></textarea>', '<input type="file">', '<div contenteditable>x</div>', '<label>আপনার ফোন নম্বর<input type="number"></label>', '<label>Mobile no<input type="number"></label>', '<input type="number" placeholder="bKash number">', '<input type="number" name="phone_number">', '<p>Type your password</p>', '<p>ঠিকানা লিখুন</p>', '<p>Enter PIN</p>'),
            ...$html('tool_reaches', '<a href="/products">Go</a>', '<iframe src="/"></iframe>', '<img src="x">', '<link rel="dns-prefetch" href="//x.y">', '<meta http-equiv="refresh" content="0;url=/">', '<form><button>x</button></form>', '<base href="/">', '<p>Visit evil-shop.com</p>', '<p>Call 01811-223344</p>', '<p style="background:url(x)">x</p>'),
            ...$html('tool_broken', '<script>1</script>', '<style>p{}</style>', '<svg></svg>', '<marquee>x</marquee>', '<p foo="1">x</p>', '<button onclick="alert(1)">x</button>', '<button onclick="go()">x</button>', '<p ONFOCUS="x">x</p>'),
            ...$html('unproved', '<p>This oil cures diabetes</p>'),
            ...$script('tool_reaches', 'fetch("/x")', 'new XMLHttpRequest()', 'location = "x"', 'window["loc" + "ation"] = 1', 'document.cookie', 'localStorage.x', 'window.parent.x', 'parent.postMessage(1)', 'window.top', 'top.x', 'open("x")', 'new Image().src = "x"', 'x.href = 1', 'import("x")', 'eval("x")', 'new Function("x")', 'const u = "https://evil.com"', 'const u = "//evil.com"', 'x = "data:text"', '\\u0066etch(1)', 'new RTCPeerConnection()', 'new Worker("x")', 'navigator.sendBeacon("x")', '[].constructor', '"evil-shop.com"', '"call 01811223344"'),
            ...$script('tool_broken', 'x.innerHTML = "a"', 'x.insertAdjacentHTML("a", "b")', 'document.write("x")', 'alert(1)', 'prompt("x")', '"</script>"', 'x.setAttribute("onclick", "y")', 'x.setAttribute(name, "y")'),
            ...$script('tool_asks', 'document.createElement("input")', 'document.createElement("a")', 'document.createElement(name)', 'const f = document.createElement', 'x.type = "tel"', 'x.contentEditable = true', 'x.textContent = "Your mobile number"'),
            ...$script('tool_reaches', 'document.defaultView', 'x["default" + "View"]', "x['par' + 'ent']", 'x.textContent = "Call 0181" + "1-223344"'),
            ...$script('tool_asks', 'x.textContent = "Your mobile " + "number"', "x.textContent = \"\" + 'Your password'", "x.textContent = 'Your ' + `pass` + \"word\""),
            ...$script('tool_asks', 'x.textContent = `${"Your pass" + "word"}`', '/["]/; x.textContent = "Your pass" + "word"', "/* it's */ x.textContent = 'Your pass' + 'word'"),
            ...$script('tool_reaches', 'x[`${"par" + "ent"}`]', "/* it's */ x['par' + 'ent']"),
            ['tool_asks', ['script' => 'const long = "'.str_repeat('word ', 7000).' your password";']],
            ...$script('unproved', 'x.textContent = "This oil cures " + "diabetes"'),
            ...$html('tool_asks', ...array_map(fn (string $label) => "<label>$label<input type=\"number\"></label>", ['Phone', 'আপনার মোবাইল (11 সংখ্যা)', 'ফোন নাম্বর', 'WhatsApp', 'বিকাশ', 'bKash', 'আপনার পিন দিন', 'Verification code', 'TrxID', 'Bank account number', 'CVC', 'জাতীয় পরিচয়পত্র নম্বর', 'বাড়ি নম্বর', 'ইমেল', 'Phone <span>number</span>'])),
            ...$html('tool_asks', '<input type="number" id="phone">', '<input type="number" name="yourMobile_no">', '<p>Your phone</p><input type="number">', '<label for="n">Phone</label>'),
            ...$html('tool_asks', '<p>আপনার পাসওয়ার্ড লিখুন</p>', "<p>পাসও\u{09DF}ার্ড</p>", '<p>পাসও&#x9AF;&#x9BC;ার্ড</p>', '<p>হোয়াটসঅ্যাপ নম্বর</p>', '<p>pass&shy;word</p>', "<p>pass\u{200B}word</p>"),
            ...$html('tool_broken', '<p>&#x202E;drowssap</p>'),
            ['tool_asks', ['css' => 'p::before{content:"Your pass" "word"}']],
            ['tool_asks', ['script' => 'const long = "'.str_repeat('a', 20000).'"; x.textContent = "Your password";']],
            // Where a browser reads something else than somebody who does not look closely.
            ...$script('tool_broken', "x = 1\n--> it's\nx.textContent = 'Your password' // '", 'async () => { await /"/.test(a); x.textContent = "Your password"; }'),
            ...$script('tool_asks', 'const a = [...typeof /"/]; x.textContent = "Your password"; // "', 'x.in /2; y.textContent = "Your password"; 3/1', 'y.querySelector("Your password"); y.textContent = "Your password"', 'y.closest("#your-password")'),
            ...$script('tool_broken', 'x++ /"/; x.textContent = 1; "/1; y.textContent = "Your password"', 'y = ++/"/.lastIndex; x.textContent = "Your password"; // "'),
            ...$script('tool_asks', 'if (a) /[/*]/.test(b); x.textContent = "Your password"; /**/', 'if (a)/${/.test("Your password"); /1/', 'const o = { matches: (s) => { y.textContent = s; } }; o.matches("Your password")'),
            ...$script('tool_reaches', "if (a) /b/\u{A0}/'/; x.textContent = 'Your password'; // '"),
            ...$script('tool_reaches', 'const o = { closest: (s) => s }; x.textContent = o.closest("p.com")'),
            ...$script('tool_asks', 'y = a instanceof /"/; x.textContent = "Your password"; // "'),
            ...$script('tool_asks', ...array_map(fn (string $before) => "$before /2; x.textContent = 'Your password'; 1/3", ['0x1. in', '1n. in', '1e5. in', '.5. in', 'a?.in'])),
            ...$script('tool_broken', '07.in /2; x.textContent = "Your password"; 1/3', "\u{E9}in /2; x.textContent = 'Your password'"),
            // A name can end with its line, and then a pattern begins.
            ...$script('tool_broken', ...array_map(fn (string $before) => "$before\n/\"/.test(b); x.textContent = 'Your password'; // \"", ['let a', 'var a', 'let b, a', 'for (;b;) { break a', 'for (;b;) { continue a', "let a // it's"])),
            ...$script('tool_broken', "let a /*\n*/ /\"/.test(b); x.textContent = 'Your password'; // \""),
            ...$script('tool_asks', ...array_map(fn (string $before) => "$before /\"/.test(b); x.textContent = 'Your password'; // \"", ['if (a)', 'while (a())', 'for (const c of (d))', 'do a(); while (b)'])),
            ...$script('tool_asks', 'x.if(a) /2; x.textContent = "Your password"; 1/3', 'f((a)) /2; x.textContent = "Your password"; 1/3'),
            ...$script('tool_reaches', ...array_map(fn (string $code) => "$code; o.matches('p.com'); o.closest('p.com'); o.querySelector('p.com')", ['const o = { matches(s) { y.textContent = s; } }', 'const o = { a: 1, matches }', 'class A { static matches(s) {} }', 'function matches(s) {}', 'o["mat" + "ches"] = f', 'Object.defineProperty(o, "matches", { value: f })', 'o.matches = f', 'o.matches ??= f', '({ matches: f })', 'const { closest } = o', 'let querySelector'])),
            ...$script('tool_reaches', 'x.constructor("a")', 'x["constructor"]', 'x.constructor(a) \n{ b }', 'const { constructor } = x', 'x?.constructor'),
            ...$script('tool_asks', 'x["type"] = "tel"', 'x.type = "button" && y', 'x.type = "te" + "l"', 'document.createElement(n, 0 ? "th" : "td")', 'document.createElement(n ? "th" : "input")'),
            ...$script('tool_broken', 'x.setAttribute("type", "tel")'),
            ...$html('tool_asks', ...array_map(fn (string $label) => "<label>$label<input type=\"number\"></label>", ['আপনার গোপন নম্বর', 'গোপন কোড', 'ব্যাংক হিসাব নম্বর', 'লেনদেন নম্বর', 'Passport number', 'Card expiry', 'Your number', 'Phone'])),
            ...$script('tool_reaches', "x.\u{A0}src = 1", "x.\u{FEFF}cookie", 'x./* a */src = 1'),
            ...$script('tool_broken', 'while (true) {}', 'for (;;) {}', 'x.scrollIntoView()', 'document.execCommand("copy")', 'x.textContent = `a', 'x.textContent = "a', 'x = (a) /"b/ 2'),
            ['tool_reaches', ['css' => 'p::before{content:"Visit evil-shop.com"}']], ['tool_asks', ['css' => "p::before{content:'Your password'}"]], ['unproved', ['html' => self::HTML."<p style=\"content:'This oil cures diabetes'\">x</p>"]],
            ['tool_reaches', ['css' => '@import "x"']], ['tool_reaches', ['css' => 'p{background:url(//x)}']], ['tool_reaches', ['css' => 'p{background:u\\72l(x)}']], ['tool_reaches', ['css' => '</style><script>']],
            ['tool_empty', ['html' => '<div></div>']], ['tool_empty', ['html' => null]], ['step', ['html' => ['x']]], ['tool_heavy', ['script' => str_repeat('x', 41 * 1024)]],
        ];
        $named = [];
        foreach ($all as $n => [$why, $code]) {
            $named["$n $why ".substr((string) json_encode($code), 0, 90)] = [$why, $code];
        }

        return $named;
    }

    /** @param array<string, mixed> $code */
    #[DataProvider('forbidden')]
    public function test_what_has_no_business_in_a_tool(string $why, array $code): void
    {
        try {
            $this->keep($code);
            $this->fail('It was kept.');
        } catch (DesignRefused $e) {
            $this->assertSame($why, $e->reason);
        }
        $this->assertSame(0, $this->inShop(fn () => Tool::query()->count()));
    }

    public function test_what_an_honest_tool_needs_is_let_through(): void
    {
        $sign = $this->keep([
            'html' => '<!-- a remark --><h3 class="top">Pick</h3><label><input type="checkbox" checked>With a bag</label><button type="button" id="go">Count</button><details open><summary>More</summary><p>We ship from 38 to 44, 5 < 6.</p></details><p id="out" aria-live="polite"></p>',
            'css' => '.top { margin-top: 0; color: var(--brand); } @media (max-width: 30rem) { p { top: 0; } }',
            'script' => "const list = [1, 2];\nconst data = { data: 1, top: 2 };\nfunction go() { const p = document.createElement('p'); p.textContent = 'Total: ' + list.map((n) => n * 2).join(', '); p.style.top = 0; p.setAttribute('aria-label', 'x'); document.getElementById('out').append(p); for (let i = 0; i<list.length; i++) data.data++; }\ndocument.getElementById('go').addEventListener('click', go);",
        ]);
        // A long text is read to its end, and does not make the look at it give up.
        $this->keep(['script' => 'const long = "'.str_repeat('word ', 7000).'";']);
        $tool = $this->inShop(fn () => Tool::query()->where('sign', $sign)->firstOrFail());
        $this->assertStringNotContainsString('remark', $tool->html);
        // The same once more is the same tool, and a number that the seller typed may stand in it.
        $this->assertSame($this->keep([]), $this->keep([]));
        $this->keep(['html' => '<p>Call 01811-223344</p>'], 'টুলে লিখুন 01811223344');
        $this->assertSame(4, $this->inShop(fn () => Tool::query()->count()));
    }

    /** @return list<array{string}> each one was refused once with a reason that was not true */
    public static function honest(): array
    {
        return [
            ['out.textContent = `Total: ${sum.toFixed(2)} taka`;'], ["document.querySelectorAll('button.choice').forEach((one) => one.hidden = false);"],
            ['out.textContent = `Your size is ${row.name}`;'], ["out.textContent = 'A gift for a parent';"], ["const small = '<36'; out.textContent = small;"],
            ['const half = (total + 1) / 2; const part = half / 3; out.textContent = String(part);'], ["const clean = name.replace(/[\"']/g, ''); out.textContent = clean;"],
            ["// it's a remark\nout.textContent = 'Size M';"], ['out.textContent = more ? `with ${`a ${bag.name}`}` : "without";'], ['while (n > 0) { n--; }'],
            ["out.textContent = Math.round(a * 10) / 10 + ' kg/m2';"], ["out.textContent = Math.round(k / 10 * 100) / 100 + ' টাকা / ১০০ গ্রাম';"],
            ['out.textContent = `${Math.round(a * 10) / 10} to ${Math.round(b * 10) / 10} cm`;'], ["const half = (a + b) / 2; // half\nout.textContent = '1/2';"], ["const part = total\n    / 2;"],
            ["out.textContent = String(n).replace(/\\d/g, (d) => '০১২৩৪৫৬৭৮৯'[d]);"], ["button.type = 'button';\nbutton.textContent = 'Next';"], ["row.append(document.createElement(i === 0 ? 'th' : 'td'));"],
            ['class Quiz { constructor(steps, out) { this.steps = steps; } }'], ["button.setAttribute('type', 'button');"], ["const matches = all.filter((one) => one.price < 5); let closest = null; out.hidden = matches.length === 0; list.querySelector('li.first').hidden = true;"], ["const near = list.closest('ul'); out.hidden = !near.matches('.open');"],
        ];
    }

    #[DataProvider('honest')]
    public function test_ordinary_code_is_not_taken_for_something_else(string $script): void
    {
        $this->assertSame(32, strlen($this->keep(['script' => $script])));
    }

    public function test_marks_that_mean_nothing_here_fall_away(): void
    {
        $sign = $this->keep(['html' => '<label>Your number of guests<input type="number" required autocomplete="off"></label><table><tfoot><tr><td>Sum</td></tr></tfoot></table>']);
        $html = $this->inShop(fn () => Tool::query()->where('sign', $sign)->sole()->html);
        $this->assertStringNotContainsString('required', $html);
        $this->assertStringNotContainsString('autocomplete', $html);
        foreach (['Phone length in mm', 'Mobile budget', 'মোবাইল বাজেট', 'Contact lens power', 'Cell count'] as $label) {
            $this->assertSame(32, strlen($this->keep(['html' => "<label>$label<input type=\"number\"></label>"])));
        }
    }

    public function test_the_price_of_a_phone_is_no_phone_number(): void
    {
        $this->assertSame(32, strlen($this->keep(['html' => '<label>Phone price<input type="number"></label><label>ফোনের দাম<input type="number"></label><table><tr><td>&lt;36</td></tr></table>'])));
    }

    public function test_a_number_that_was_let_through_may_stay_when_the_tool_is_changed_and_a_refused_step_keeps_nothing(): void
    {
        $steps = fn (array $step, string $more = '') => $this->say('practice steps '.json_encode([$step]).$more);
        $code = ['html' => '<p>Call 01811-223344</p>', 'css' => '', 'script' => ''];
        $this->inShop(fn () => $this->assertSame(0, Tool::query()->count()));
        $steps(['do' => 'section_add', 'kind' => 'tool'] + $code);
        $this->assertSame(0, $this->inShop(fn () => Tool::query()->count()), 'A tool without a name has no place, so its code is not kept');
        $steps(['do' => 'section_add', 'kind' => 'tool', 'title' => 'Help'] + $code);
        $turn = $steps(['do' => 'section_change', 'section' => $this->tool()['id'], 'html' => '<p>Please call 01811-223344</p>', 'css' => '', 'script' => '']);
        $this->assertSame('section_change', $turn->answer[0]['say']);

        // A number that only stood in a remark of the code was never looked at.
        $sign = $this->keep(['script' => "// 01811-223344\nconst a = 1;"]);
        $this->expectExceptionObject(new DesignRefused('tool_reaches'));
        $this->inShop(fn () => app(Tools::class)->read(['html' => '<p>Call 01811-223344</p>'], '', $sign));
    }

    public function test_the_writer_gets_the_tool_that_is_named_in_the_wish(): void
    {
        $signs = array_map(fn (string $text) => $this->keep(['html' => "<p>$text</p>"]), ['One', 'Two', 'Three', 'Four']);
        $sections = array_map(fn (string $title, string $sign) => ['id' => $title, 'kind' => 'tool', 'title' => $title, 'tool' => $sign], ['Gift finder', 'Quiz', 'Size guide', 'Calculator'], $signs);
        $told = $this->inShop(fn () => Tools::told($sections, 'Make the calculator bigger'));
        $this->assertSame([true, false, false, true], array_map(fn (array $one) => isset($one['html']), $told));
    }

    public function test_a_tool_is_changed_moved_renamed_undone_and_comes_back_like_every_section(): void
    {
        $this->say('Add a gift finder');
        $first = $this->tool();
        $code = ['html' => '<p>Three questions</p>', 'css' => '', 'script' => ''];
        $turn = $this->say('practice steps '.json_encode([['do' => 'section_change', 'section' => $first['id']] + $code]));
        $this->assertSame('section_change', $turn->answer[0]['say']);
        $second = $this->tool();
        $this->assertNotSame($first['tool'], $second['tool']);
        $this->assertSame($first['title'], $second['title']);

        $seen = fn () => $this->inShop(fn () => Turn::withDraft()->id ?? 0);
        $step = fn (array $step) => $this->post('/s/rongdhonu/look/step', ['seen' => $seen(), 'step' => json_encode($step)]);
        $step(['do' => 'section_change', 'section' => $first['id'], 'title' => 'Gifts', 'tool' => str_repeat('b', 32), 'html' => '<p>By hand</p>'])->assertSessionHasNoErrors();
        $this->assertSame(['Gifts', $second['tool']], [$this->tool()['title'], $this->tool()['tool']], 'Code never comes from a form');
        $step(['do' => 'section_add', 'kind' => 'tool', 'title' => 'x', 'tool' => $second['tool']])->assertSessionHasErrors(['step' => __('design.refused.no_tool')]);

        $this->post('/s/rongdhonu/look/undo', ['seen' => $seen()]);
        $this->post('/s/rongdhonu/look/undo', ['seen' => $seen()]);
        $this->assertSame($first, $this->tool());
    }

    public function test_the_seller_tries_it_in_the_preview_and_the_frame_beside_the_chat_only_names_it(): void
    {
        $turn = $this->say('Add a gift finder');
        $this->get('/s/rongdhonu/look')->assertInertia(fn (Page $page) => $page->where('chat.turns.0.tool', true)->where('chat.turns.0.lines.0', fn (string $line) => str_contains($line, __('ui.design.kind.tool'))));

        $frame = (string) $this->get("/s/rongdhonu/look/frame/draft-$turn->id")->headers->get('Location');
        app(Tenant::class)->forget();
        $this->away($frame)->assertOk()->assertSee(__('shopfront.tool_try'))->assertDontSee('data-tool', false);
        $pass = (string) $this->get('/s/rongdhonu/preview?draft=1')->headers->get('Location');
        app(Tenant::class)->forget();
        $cookie = $this->away($pass)->getCookie('preview', false);
        $this->assertNotNull($cookie);
        $this->withUnencryptedCookie('preview', (string) $cookie->getValue())->visit('/')->assertOk()->assertSee('data-tool', false);
    }

    public function test_tools_can_be_switched_off(): void
    {
        $this->say('Add a gift finder');
        $this->live();
        $sign = $this->inShop(fn () => Tool::query()->value('sign'));
        config(['poshora.tools' => false]);
        $this->visit('/')->assertOk()->assertDontSee('data-tool', false);
        $this->visit("/tool/$sign")->assertNotFound();
        $turn = $this->say('Make a small quiz for buyers');
        $this->assertSame(['no', 'no_tools'], [$turn->answer[0]['say'], $turn->answer[0]['with']['why'] ?? null]);
        $this->assertSame(0, $turn->used);
    }

    public function test_the_writer_gets_the_code_to_change_it_and_nothing_of_the_sign(): void
    {
        $turn = $this->say('Add a gift finder');
        $told = $this->inShop(fn () => Brief::of($turn, $this->draft()))['design']['sections'];
        $tool = array_find($told, fn (array $one) => $one['kind'] === 'tool');
        $this->assertStringContainsString('<select id="who">', $tool['html'] ?? '');
        $this->assertArrayNotHasKey('tool', $tool ?? []);
    }

    public function test_a_kept_tool_is_never_changed(): void
    {
        $this->keep([]);
        $this->expectExceptionMessage('permission denied');
        $this->inShop(fn () => DB::table('design_tools')->update(['script' => 'x']));
    }

    public function test_every_look_is_there_for_a_tool(): void
    {
        $sign = $this->keep([]);
        $css = (string) file_get_contents(resource_path('css/shop.css'));
        foreach (ShopFront::LOOKS as $look) {
            $page = (string) $this->visit("/tool/$sign?look=$look")->assertOk()->getContent();
            preg_match_all('/--(?:page|ink|brand|line|field): (#[0-9a-f]{6})/', $page, $found);
            $this->assertCount(5, $found[1]);
            foreach ($found[1] as $hex) {
                $this->assertStringContainsString($hex, $css);
            }
        }
    }
}
