<?php

declare(strict_types=1);

namespace DevWizard\Textify\Tests;

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\Providers\LogProvider;

it('rejects empty messages by default (required)', function () {
    $provider = new LogProvider([]);

    $message = TextifyMessage::create('01712345678', '', 'TestSender');
    $response = $provider->send($message);

    expect($response->isSuccessful())->toBeFalse();
    expect($response->getErrorCode())->toBe('INVALID_MESSAGE_CONTENT');
    expect($response->getErrorMessage())->toContain('field is required');
});

it('accepts empty messages when not required (nullable)', function () {
    // Temporarily override config to make message not required (nullable)
    config(['textify.validation.message.required' => false]);

    $provider = new LogProvider([]);

    $message = TextifyMessage::create('01712345678', '', 'TestSender');
    $response = $provider->send($message);

    expect($response->isSuccessful())->toBeTrue();

    // Reset config
    config(['textify.validation.message.required' => true]);
});

it('rejects messages shorter than minimum length', function () {
    config(['textify.validation.message.min' => 5]);

    $provider = new LogProvider([]);

    $message = TextifyMessage::create('01712345678', 'Hi', 'TestSender');
    $response = $provider->send($message);

    expect($response->isSuccessful())->toBeFalse();
    expect($response->getErrorCode())->toBe('INVALID_MESSAGE_CONTENT');
    expect($response->getErrorMessage())->toContain('must be at least 5 character');

    // Reset config
    config(['textify.validation.message.min' => 1]);
});

it('rejects messages longer than maximum length', function () {
    config(['textify.validation.message.max' => 10]);

    $provider = new LogProvider([]);

    $message = TextifyMessage::create('01712345678', 'This message is way too long', 'TestSender');
    $response = $provider->send($message);

    expect($response->isSuccessful())->toBeFalse();
    expect($response->getErrorCode())->toBe('INVALID_MESSAGE_CONTENT');
    expect($response->getErrorMessage())->toContain('may not be greater than 10 characters');

    // Reset config
    config(['textify.validation.message.max' => null]);
});

it('accepts valid messages', function () {
    $provider = new LogProvider([]);

    $message = TextifyMessage::create('01712345678', 'Valid message content', 'TestSender');
    $response = $provider->send($message);

    expect($response->isSuccessful())->toBeTrue();
});

it('validates whitespace-only messages as empty', function () {
    $provider = new LogProvider([]);

    $message = TextifyMessage::create('01712345678', '   ', 'TestSender');
    $response = $provider->send($message);

    expect($response->isSuccessful())->toBeFalse();
    expect($response->getErrorCode())->toBe('INVALID_MESSAGE_CONTENT');
    expect($response->getErrorMessage())->toContain('field is required');
});

it('counts characters, not bytes', function (int $max, bool $success) {
    config(['textify.validation.message.max' => $max, 'textify.validation.message.min' => 1]);

    $response = (new LogProvider([]))->send(TextifyMessage::create('01712345678', str_repeat('আ', 60)));

    expect($response->isSuccessful())->toBe($success);
})->with([[60, true], [59, false]]);

it('applies the minimum length to characters', function () {
    config(['textify.validation.message.min' => 5]);

    $response = (new LogProvider([]))->send(TextifyMessage::create('01712345678', 'আমি'));

    expect($response->getErrorMessage())->toContain('at least 5');
});

it('ignores a maximum length that is not a number', function (mixed $max) {
    config(['textify.validation.message.max' => $max]);

    expect((new LogProvider([]))->send(TextifyMessage::create('01712345678', 'Hello'))->isSuccessful())->toBeTrue();
})->with(['', 'none', null]);

it('sends the message "0"', function () {
    expect((new LogProvider([]))->send(TextifyMessage::create('01712345678', '0'))->isSuccessful())->toBeTrue();
});
