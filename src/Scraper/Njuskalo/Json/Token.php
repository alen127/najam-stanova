<?php

declare(strict_types=1);

namespace App\Scraper\Njuskalo\Json;

use Symfony\Component\JsonStreamer\Attribute\JsonStreamable;
use Symfony\Component\JsonStreamer\Attribute\StreamedName;

/** A key that is missing leaves its property uninitialized. */
#[JsonStreamable]
final class Token
{
    #[StreamedName('access_token')]
    public string $accessToken;
    /** In seconds. */
    #[StreamedName('expires_in')]
    public int $expiresIn;
}
