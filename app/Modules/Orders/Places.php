<?php

namespace App\Modules\Orders;

/**
 * The 64 districts as people write them, to guess the delivery area from an address.
 * Written with the one-sign letters that CleanText makes of everything typed.
 */
final class Places
{
    private const OUTSIDE = [
        'ফরিদপুর', 'গাজীপুর', 'গোপালগঞ্জ', 'কিশোরগঞ্জ', 'মাদারীপুর', 'মানিকগঞ্জ', 'মুন্সিগঞ্জ', 'মুন্সীগঞ্জ', 'নারায়ণগঞ্জ', 'নরসিংদী', 'রাজবাড়ী', 'রাজবাড়ি', 'শরীয়তপুর', 'টাঙ্গাইল', 'টাংগাইল',
        'বান্দরবান', 'ব্রাহ্মণবাড়িয়া', 'চাঁদপুর', 'চট্টগ্রাম', 'কুমিল্লা', 'কক্সবাজার', 'ফেনী', 'ফেনি', 'খাগড়াছড়ি', 'লক্ষ্মীপুর', 'লক্ষীপুর', 'নোয়াখালী', 'নোয়াখালি', 'রাঙামাটি', 'রাঙ্গামাটি',
        'বগুড়া', 'চাঁপাইনবাবগঞ্জ', 'জয়পুরহাট', 'নওগাঁ', 'নাটোর', 'পাবনা', 'রাজশাহী', 'সিরাজগঞ্জ', 'দিনাজপুর', 'গাইবান্ধা', 'কুড়িগ্রাম', 'লালমনিরহাট', 'নীলফামারী', 'পঞ্চগড়', 'রংপুর', 'ঠাকুরগাঁও',
        'বাগেরহাট', 'চুয়াডাঙ্গা', 'যশোর', 'ঝিনাইদহ', 'খুলনা', 'কুষ্টিয়া', 'মাগুরা', 'মেহেরপুর', 'নড়াইল', 'সাতক্ষীরা', 'বরগুনা', 'বরিশাল', 'ভোলা', 'ঝালকাঠি', 'পটুয়াখালী', 'পিরোজপুর',
        'জামালপুর', 'ময়মনসিংহ', 'নেত্রকোনা', 'নেত্রকোণা', 'শেরপুর', 'হবিগঞ্জ', 'মৌলভীবাজার', 'সুনামগঞ্জ', 'সিলেট', 'সাভার',
        'faridpur', 'gazipur', 'gopalganj', 'kishoreganj', 'madaripur', 'manikganj', 'munshiganj', 'narayanganj', 'narsingdi', 'rajbari', 'shariatpur', 'tangail',
        'bandarban', 'brahmanbaria', 'chandpur', 'chattogram', 'chittagong', 'cumilla', 'comilla', 'coxs bazar', "cox's bazar", 'feni', 'khagrachhari', 'lakshmipur', 'noakhali', 'rangamati',
        'bogura', 'bogra', 'chapainawabganj', 'joypurhat', 'naogaon', 'natore', 'pabna', 'rajshahi', 'sirajganj', 'dinajpur', 'gaibandha', 'kurigram', 'lalmonirhat', 'nilphamari', 'panchagarh', 'rangpur', 'thakurgaon',
        'bagerhat', 'chuadanga', 'jashore', 'jessore', 'jhenaidah', 'khulna', 'kushtia', 'magura', 'meherpur', 'narail', 'satkhira', 'barguna', 'barishal', 'barisal', 'bhola', 'jhalokati', 'patuakhali', 'pirojpur',
        'jamalpur', 'mymensingh', 'netrokona', 'sherpur', 'habiganj', 'moulvibazar', 'sunamganj', 'sylhet', 'savar',
    ];

    private const DHAKA = [
        'ঢাকা', 'মিরপুর', 'উত্তরা', 'ধানমন্ডি', 'গুলশান', 'বনানী', 'মোহাম্মদপুর', 'বাড্ডা', 'রামপুরা', 'যাত্রাবাড়ী', 'যাত্রাবাড়ি', 'মগবাজার', 'খিলগাঁও',
        'dhaka', 'mirpur', 'uttara', 'dhanmondi', 'gulshan', 'banani', 'mohammadpur', 'badda', 'rampura', 'jatrabari', 'mogbazar', 'khilgaon',
    ];

    /** Behind the name of a place these make it the name of a building or a street. */
    private const NOT_THERE = '(?! ?(?:হাউজ|হাউস|ভিলা|ভবন|টাওয়ার|রোড|সড়ক|স্টোর|হোটেল|প্লাজা|house|villa|tower|road|store|hotel|plaza|bhaban))';

    /** @return 'dhaka'|'outside'|null null when the address does not say */
    public static function area(string $address): ?string
    {
        // Another district first: some of them also have a place called Mirpur.
        return match (true) {
            preg_match(self::pattern(self::OUTSIDE), $address) === 1 => 'outside',
            preg_match(self::pattern(self::DHAKA), $address) === 1 => 'dhaka',
            default => null,
        };
    }

    /** The same text without the names of places. */
    public static function without(string $text): string
    {
        return preg_replace(self::pattern([...self::OUTSIDE, ...self::DHAKA]), ' ', $text) ?? $text;
    }

    /** @param list<string> $places */
    private static function pattern(array $places): string
    {
        return '/(?:'.implode('|', $places).')'.self::NOT_THERE.'/iu';
    }
}
