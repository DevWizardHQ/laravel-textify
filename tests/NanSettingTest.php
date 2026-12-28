<?php

declare(strict_types=1);

use DevWizard\Textify\Facades\Textify;

it('treats NAN as an invalid flag or sender', function () {
    config()->set('textify.default', 'array');
    config()->set('textify.routing.strict_via', NAN);
    config()->set('textify.routing.circuit_breaker.enabled', NAN);
    config()->set('textify.fallback_on_timeout', NAN);
    config()->set('textify.logging.enabled', NAN);
    config()->set('textify.events.enabled', NAN);
    config()->set('textify.senders', ['brand' => ['array' => NAN]]);
    config()->set('textify.providers.array.verify_ssl', NAN);

    $config = Textify::manager()->routingConfig();

    expect($config->strictVia)->toBeFalse()
        ->and($config->breakerEnabled)->toBeTrue()
        ->and($config->fallbackOnTimeout)->toBeFalse()
        ->and($config->senders)->toBe(['brand' => []])
        ->and($config->problems)->toHaveCount(3)
        ->and(Textify::from('brand')->send('01711111111', 'Hi')->isSuccessful())->toBeTrue();
});
