<?php

namespace App\Modules\Woo;

/** WooCommerce keeps a district as a code (ISO 3166-2). A courier needs the name. */
final class Districts
{
    private const NAMES = [
        1 => 'Bandarban', 'Barguna', 'Bogura', 'Brahmanbaria', 'Bagerhat', 'Barishal', 'Bhola', 'Cumilla', 'Chandpur', 'Chattogram', "Cox's Bazar", 'Chuadanga', 'Dhaka',
        'Dinajpur', 'Faridpur', 'Feni', 'Gopalganj', 'Gazipur', 'Gaibandha', 'Habiganj', 'Jamalpur', 'Jashore', 'Jhenaidah', 'Joypurhat', 'Jhalokati', 'Kishoreganj', 'Khulna',
        'Kurigram', 'Khagrachhari', 'Kushtia', 'Lakshmipur', 'Lalmonirhat', 'Manikganj', 'Mymensingh', 'Munshiganj', 'Madaripur', 'Magura', 'Moulvibazar', 'Meherpur',
        'Narayanganj', 'Netrokona', 'Narsingdi', 'Narail', 'Natore', 'Chapainawabganj', 'Nilphamari', 'Noakhali', 'Naogaon', 'Pabna', 'Pirojpur', 'Patuakhali', 'Panchagarh',
        'Rajbari', 'Rajshahi', 'Rangpur', 'Rangamati', 'Sherpur', 'Satkhira', 'Sirajganj', 'Sylhet', 'Sunamganj', 'Shariatpur', 'Tangail', 'Thakurgaon',
    ];

    /** The name, or the text itself when it is no code. */
    public static function name(string $code): string
    {
        return preg_match('/^BD-([0-9]{2})$/D', $code, $found) === 1 ? self::NAMES[(int) $found[1]] ?? '' : $code;
    }
}
