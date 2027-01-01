<?php

namespace App\Modules\Names;

/** Who a name belongs to: a person, or a company with a person in it. Never we. */
final readonly class Holder
{
    /** The world's list of names takes English letters only. */
    private const PLAIN = 'regex:/^[\x20-\x7E]+$/D';

    public function __construct(
        public string $kind,
        public string $name,
        public ?string $company,
        public string $mail,
        public string $phone,
        public string $address,
        public string $city,
        public string $postcode,
    ) {}

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'kind' => ['required', 'in:person,company'],
            // First and last name are asked for apart by every seller.
            'name' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z][A-Za-z.\'-]*( [A-Za-z][A-Za-z.\'-]*)+$/D'],
            'company' => ['required_if:kind,company', 'nullable', 'string', 'max:100', self::PLAIN],
            'mail' => ['required', 'string', 'max:120', 'email:rfc', self::PLAIN],
            'phone' => ['required', 'string', 'max:20'],
            'address' => ['required', 'string', 'max:120', self::PLAIN],
            'city' => ['required', 'string', 'max:60', self::PLAIN],
            'postcode' => ['required', 'string', 'regex:/^[0-9]{4}$/D'],
        ];
    }

    /** @param array<string, mixed> $words */
    public static function from(array $words): self
    {
        $word = fn (string $name): string => is_string($words[$name] ?? null) ? $words[$name] : '';
        $company = $word('kind') === 'company';

        return new self($company ? 'company' : 'person', $word('name'), $company ? $word('company') : null, $word('mail'), $word('phone'), $word('address'), $word('city'), $word('postcode'));
    }

    /** @return array<string, string|null> */
    public function words(): array
    {
        return get_object_vars($this);
    }
}
