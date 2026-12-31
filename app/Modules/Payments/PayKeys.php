<?php

namespace App\Modules\Payments;

/** The four words that open one merchant account. */
final class PayKeys
{
    public const NAMES = ['username', 'password', 'app_key', 'app_secret'];

    public function __construct(
        #[\SensitiveParameter] public readonly string $username,
        #[\SensitiveParameter] public readonly string $password,
        #[\SensitiveParameter] public readonly string $appKey,
        #[\SensitiveParameter] public readonly string $appSecret,
    ) {}

    /** @param array<string, string> $keys */
    public static function from(#[\SensitiveParameter] array $keys): self
    {
        return new self($keys['username'] ?? '', $keys['password'] ?? '', $keys['app_key'] ?? '', $keys['app_secret'] ?? '');
    }

    /** Only who has all four comes to the same door. */
    public function door(): string
    {
        return hash_hmac('sha256', implode("\n", [$this->username, $this->password, $this->appKey, $this->appSecret]), (string) config('app.key'));
    }
}
