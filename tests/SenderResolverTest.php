<?php

declare(strict_types=1);

use DevWizard\Textify\Routing\SenderResolver;

it('resolves the masking name per provider', function (string|array|null $from, string $provider, ?string $name, bool $missing) {
    $resolver = new SenderResolver(['Amar Seba' => ['mimsms' => 'AMARSEBA', 'revesms' => '']]);

    expect($resolver->nameFor($from, $provider))->toBe($name)->and($resolver->isMissing($from, $provider))->toBe($missing);
})->with([
    'no sender' => [null, 'mimsms', null, false],
    'empty sender' => ['', 'mimsms', null, false],
    'empty array' => [[], 'mimsms', null, false],
    'plain name for every provider' => ['ACME', 'revesms', 'ACME', false],
    'named sender' => ['Amar Seba', 'mimsms', 'AMARSEBA', false],
    'named sender, empty entry' => ['Amar Seba', 'revesms', null, true],
    'named sender, no entry' => ['Amar Seba', 'bulksmsbd', null, true],
    'key match is exact' => ['amar seba', 'mimsms', 'amar seba', false],
    'per-call array' => [['mimsms' => 'ACME'], 'mimsms', 'ACME', false],
    'per-call array, no entry' => [['mimsms' => 'ACME'], 'revesms', null, true],
    'per-call array, number' => [['mimsms' => 8809612345678], 'mimsms', '8809612345678', false],
    'per-call array, bad entry' => [['mimsms' => ['ACME']], 'mimsms', null, true],
    'per-call array, boolean' => [['mimsms' => true], 'mimsms', null, true],
    'per-call array, blank' => [['mimsms' => '  '], 'mimsms', null, true],
    'per-call array, padded' => [['mimsms' => ' ACME '], 'mimsms', 'ACME', false],
]);
