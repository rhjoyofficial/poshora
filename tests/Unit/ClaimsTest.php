<?php

namespace Tests\Unit;

use App\Modules\Catalogue\Claims;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClaimsTest extends TestCase
{
    /** @return list<array{string}> */
    public static function claims(): array
    {
        return array_map(fn (string $text) => [$text], [
            'ডায়াবেটিস সারায়', 'ক্যান্সার প্রতিরোধ করে', '১০০% গ্যারান্টি', 'কোনো পার্শ্বপ্রতিক্রিয়া নেই', 'ডাক্তারের পরামর্শে তৈরি',
            '৭ দিনে ওজন কমায়', '১০০% খাঁটি মধু', 'Cures diabetes fast', 'No side effects at all', 'diabetes komay',
            'ojon komay 7 dine', 'Doctor recommended', 'clinically proven formula', 'গ্যাস্ট্রিক দূর করে', 'রোগ প্রতিরোধ ক্ষমতা বাড়ায়',
            'Lose 5 kg in 10 days', 'ত্বক ফর্সা করে', 'BSTI অনুমোদিত', 'c.u.r.e.s cancer', "cu\u{200B}res cancer",
            'ＣＵＲＥＳ cancer', '𝐂𝐮𝐫𝐞𝐬 cancer', 'বাতের ব্যথা কমায়', 'চুল পড়া বন্ধ করে', 'হাই প্রেসার নিয়ন্ত্রণে রাখে',
            'ভেজালমুক্ত ঘি', 'Result guaranteed', 'রং উঠবে না গ্যারান্টি', 'weight loss tea', 'Relieves joint pain',
            'কালোজিরা সর্ব রোগের মহৌষধ', 'side effect nai', '100% khati', 'সেরা গ্যারান্টি সহ', 'ডাক্তারেরা পরামর্শ দেন',
            '১০০% গ্যারান্টি, ১ বছরের গ্যারান্টি', 'c u r e s cancer', 'Boosts immunity', 'মেদ ঝরায়', 'ডায়াবেটিস রোগীর জন্য ভালো, সুগার কমাবে',
            'ডায়াবেটিস নির্মূল করে', 'হাই প্রেশার কমায়', 'ডায়াবেটিস কন্ট্রোল করে', 'কোলেস্টেরল হ্রাস করে', 'ডায়াবেটিস রোগীদের জন্য উপকারী', 'Good for diabetes', 'Cured my diabetes', 'Approved by FDA', 'diabetis komay', 'pressure komay', 'ডায়াবেটিসে উপকারী', 'Helps with diabetes', 'Best for diabetic patients', 'ক্যান্সারের ঝুঁকি কমে', 'হজম শক্তি বৃদ্ধি করে', 'হার্ট ভালো রাখে', 'ইমিউনিটি বুস্টার', 'কোনো পার্শ প্রতিক্রিয়া নেই', 'স্লিমিং চা', 'Burns belly fat',
            'ডায়াবেটিসে কার্যকর', 'ক্যান্সারে কার্যকরী', 'ব্যথায় কার্যকর', 'ডায়াবেটিসে কাজ করে', 'Effective against diabetes', 'Works for diabetes', 'diabetes e kaj kore', 'diabetes e karjokor', 'চুল পড়া রোধ করে', 'Stops hair fall', 'রক্তচাপ স্বাভাবিক রাখে', 'রক্ত পরিষ্কার করে', 'খুশকি দূর করে', 'ক্যান্সার হতে দেয় না', 'কিডনির পাথর গলায়', 'Kills dandruff', 'Treats diabetes tested by many', 'Prevents cancer testing shows', 'Relieves migraine meterless', 'Cures diabetes kit', 'ডায়াবেটিস টেস্ট করে দেখুন, ডায়াবেটিস সারায়', 'Works for diabetes testify users', 'Soothes back pain', 'চুল পড়া কমে', 'Keeps your heart healthy', 'Good for heart health', 'Fights cold and flu', 'pressure control kore', 'ব্যথা থেকে আরাম দেয়', 'ইমিউন সিস্টেম শক্তিশালী করে',
        ]);
    }

    /** @return list<array{string}> */
    public static function plain(): array
    {
        return array_map(fn (string $text) => [$text], [
            '100% cotton panjabi', '১০০% সুতি কাপড়', '১ বছরের গ্যারান্টি', 'গ্যারান্টি ১ বছর', '2 years guarantee',
            'Money back guarantee', 'মানি ব্যাক গ্যারান্টি', 'manicure set', 'secure lock', 'প্রেসার কুকার রান্নার সময় কমায়',
            'ওজন 500 গ্রাম', 'ঠান্ডা বাতাস দেয়, গরম কমায়', 'heel height 2 inch', 'Treats for your cat', 'ভালো করে ধুয়ে নিন',
            'কাপড়ের দাগ দূর করে', 'ওজন ৫০০ গ্রাম, মুখ বন্ধ করে রাখুন', '100% natural cotton', '৭ দিনের রিপ্লেসমেন্ট গ্যারান্টি', 'Weight 500 g, volume control on the wire', 'Gas burner, weight 4 kg', 'Kettle, weight 1.2 kg, reduces cooking time', 'Medicine box, weight 200 g', 'Dog treats with liver', 'ব্যাগের ওজন কম, কাঁধের চাপ কমায়', 'In 2 days white panjabi will be sent', 'High pressure washer removes dirt', 'সাবান ওজন ১০০ গ্রাম, ময়লা দূর করে', 'Infection control mask', 'Guaranteed delivery',
            'Health book', 'দাম কমানো হয়েছে', 'Fat free milk', 'হাতে কাজ করা শাড়ি',
            'ব্যথা দেয় না, নরম সোল', 'Pain au chocolat', 'cured beef', 'whole wheat', 'এক জোড়া',
            'সরিষার তেল, ঘানি ভাঙা', 'Weight 2 kg', 'Medium size', 'Iso 100 film', 'Treatment room door sign',
            'Remove the belt before washing', '৭ দিনে ডেলিভারি', 'Red pepper', '1 year warranty', 'কিডনি বিন 500 গ্রাম',
            'টাকা ফেরত', '৬ মাসের গ্যারান্টি সহ চার্জার', 'লাইফটাইম গ্যারান্টি', 'ওজনে হালকা',
            'রক্তচাপ মাপার মেশিন ভালো কাজ করে', 'Blood pressure monitor works on batteries', 'Effective stain remover', 'ডায়াবেটিস টেস্ট কিট, ঠিক কাজ করে', 'Works on 220 volt', 'রোদ রোধ করে এমন ছাতা', 'Improves grip on wet floors',
        ]);
    }

    #[DataProvider('claims')]
    public function test_a_claim_is_found(string $text): void
    {
        $this->assertNotSame([], Claims::in("A nice thing. $text"), $text);
    }

    #[DataProvider('plain')]
    public function test_a_plain_text_is_left_alone(string $text): void
    {
        $this->assertSame([], Claims::in($text), $text);
    }

    public function test_every_claim_of_a_sentence_is_told(): void
    {
        $this->assertSame([], array_diff(['cures cough', 'cures cancer', 'lose 5 kg'], Claims::flat(Claims::in('Cures cough and cures cancer, lose 5 kg'))));
        $many = Claims::in(implode("\n", array_map(fn (int $i) => "$i cures cough", range(1, 400))));
        $this->assertCount(400, $many);
    }

    public function test_a_long_text_is_read_in_no_time(): void
    {
        $start = microtime(true);
        foreach (['ডায়াবেটিস ', 'cure ', 'a ', 'গ্যারান্টি ', '1', 'c.', 'fair 1 '] as $part) {
            Claims::in(str_repeat($part, intdiv(5000, mb_strlen($part))));
        }
        $this->assertLessThan(1.0, microtime(true) - $start);
        $this->assertSame(PREG_NO_ERROR, preg_last_error());
    }
}
