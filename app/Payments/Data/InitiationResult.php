<?php

namespace App\Payments\Data;

/** What a gateway said when asked for a prompt. A card payment comes back with the gateway's card page. */
final readonly class InitiationResult
{
    /**
     * @param  array<string, mixed>  $request  what was sent (secrets removed)
     * @param  array<string, mixed>  $response  what came back
     */
    public function __construct(
        public string $providerReference,
        public array $request = [],
        public array $response = [],
        public ?string $redirectUrl = null,
    ) {}
}
