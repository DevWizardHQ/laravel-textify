<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\Exceptions\TextifyException;
use DevWizard\Textify\Facades\Textify;
use DevWizard\Textify\Providers\Bangladeshi\AlphaSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\BulkSmsBdProvider;
use DevWizard\Textify\Providers\Bangladeshi\DhorolaSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\EsmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\MimSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\ReveSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\SasBulkSmsProvider;
use DevWizard\Textify\Providers\BaseProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

function bdConfig(): array
{
    return ['api_key' => 'k', 'apikey' => 'k', 'secretkey' => 's', 'client_id' => 'c', 'username' => 'u', 'api_token' => 't', 'sender_id' => 'S'];
}

function bdProvider(string $class, array $config, Response $reply): BaseProvider
{
    $provider = new $class([...bdConfig(), ...$config]);

    (new ReflectionProperty($provider, 'client'))
        ->setValue($provider, new Client(['handler' => HandlerStack::create(new MockHandler([$reply]))]));

    return $provider;
}

function bdClasses(): array
{
    return [
        AlphaSmsProvider::class,
        BulkSmsBdProvider::class,
        DhorolaSmsProvider::class,
        EsmsProvider::class,
        MimSmsProvider::class,
        ReveSmsProvider::class,
        SasBulkSmsProvider::class,
    ];
}

function bdCodeRows(): array
{
    $table = [
        [[ReveSmsProvider::class, SasBulkSmsProvider::class], '{"Status":"%s"}', [
            'AUTHENTICATION_FAILED' => ['108', '109', '-42', '-1', '-59'],
            'SERVER_ERROR' => ['101'],
            'INVALID_MESSAGE_CONTENT' => ['114'],
            'PROVIDER_ERROR' => ['1'],
        ]],
        [[BulkSmsBdProvider::class], '%s error', [
            'SENDER_REJECTED' => ['1002', '1012', '1013', '1014', '1015', '1016', '1017'],
            'PROVIDER_ERROR' => ['1003', '1040'],
            'SERVER_ERROR' => ['1005'],
            'INSUFFICIENT_BALANCE' => ['1006', '1007'],
            'AUTHENTICATION_FAILED' => ['1011', '1018', '1019', '1020', '1021', '1031', '1032'],
        ]],
        [[AlphaSmsProvider::class], '{"error":%s,"msg":"x"}', [
            'PROVIDER_ERROR' => ['400', '404', '412'],
            'AUTHENTICATION_FAILED' => ['403', '405', '410', '411'],
            'SERVER_ERROR' => ['409'],
            'SENDER_REJECTED' => ['413'],
            'INVALID_MESSAGE_CONTENT' => ['414', '415', '420'],
            'INVALID_PHONE_NUMBER' => ['416'],
            'INSUFFICIENT_BALANCE' => ['417'],
        ]],
        [[DhorolaSmsProvider::class], '{"response":[{"status":%s}]}', [
            'INVALID_MESSAGE_CONTENT' => ['101'],
            'SENDER_REJECTED' => ['102'],
            'AUTHENTICATION_FAILED' => ['103', '104', '106', '107', '108', '109'],
            'INVALID_PHONE_NUMBER' => ['105'],
            'INSUFFICIENT_BALANCE' => ['1000'],
            'PROVIDER_ERROR' => ['2000', '2300', '3000', '4000'],
            'SERVER_ERROR' => ['3300'],
        ]],
    ];

    $rows = [];

    foreach ($table as [$classes, $body, $reasons]) {
        foreach ($classes as $class) {
            foreach ($reasons as $reason => $codes) {
                foreach ($codes as $code) {
                    $rows[class_basename($class).' '.$code] = [$class, sprintf($body, $code), $code, $reason];
                }
            }
        }
    }

    return $rows;
}

function bdUnreadableRows(): array
{
    $rows = [];

    foreach (bdClasses() as $class) {
        $rows[class_basename($class).' empty'] = [$class, ''];
        $rows[class_basename($class).' html'] = [$class, '<html>2026</html>'];
    }

    return $rows;
}

it('maps native codes', function (string $class, string $body, string $code, string $reason) {
    $response = bdProvider($class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->getErrorCode())->toBe($code)->and($response->getFailureReason())->toBe($reason);
})->with(bdCodeRows());

it('leaves an unknown native code without a reason', function (string $class, string $body, string $code) {
    $response = bdProvider($class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->getErrorCode())->toBe($code)->and($response->getFailureReason())->toBeNull();
})->with([
    'reve' => [ReveSmsProvider::class, '{"Status":"777"}', '777'],
    'mimsms' => [MimSmsProvider::class, '{"statusCode":"999"}', '999'],
]);

it('treats an unreadable reply as unconfirmed', function (string $class, string $body) {
    $response = bdProvider($class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->isFailed())->toBeTrue()->and($response->getFailureReason())->toBe('UNCONFIRMED');
})->with(bdUnreadableRows());

it('accepts integer success codes', function (string $class, string $body) {
    $response = bdProvider($class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->isSuccessful())->toBeTrue();
})->with([
    'reve' => [ReveSmsProvider::class, '{"Status":0}'],
    'mimsms' => [MimSmsProvider::class, '{"statusCode":200,"status":"Success"}'],
    'dhorola' => [DhorolaSmsProvider::class, '{"response":[{"status":"0","id":1}]}'],
    'bulksmsbd' => [BulkSmsBdProvider::class, '202'],
]);

it('honours connect_timeout', function (string $class) {
    $connectTimeout = fn (array $config) => (new ReflectionMethod($class, 'getClientConfig'))
        ->invoke(new $class([...bdConfig(), ...$config]))['connect_timeout'] ?? null;

    expect($connectTimeout(['connect_timeout' => 4]))->toBe(4)
        ->and($connectTimeout([]))->toBe(10);
})->with(bdClasses());

it('reads a success reply with any scalar type', function (string $class, string $body, ?string $messageId, ?float $cost) {
    $response = bdProvider($class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->isSuccessful())->toBeTrue()->and($response->getCost())->toBe($cost);

    if ($messageId !== null) {
        expect($response->getMessageId())->toBe($messageId);
    }
})->with([
    'alpha integer error' => [AlphaSmsProvider::class, '{"error":0,"data":{"request_id":7}}', '7', null],
    'alpha string error' => [AlphaSmsProvider::class, '{"error":"0"}', null, null],
    'reve integer id' => [ReveSmsProvider::class, '{"Status":"0","Message_ID":123}', '123', null],
    'mimsms integer id' => [MimSmsProvider::class, '{"statusCode":"200","status":"Success","trxnId":456}', '456', null],
    'bulksmsbd integer id' => [BulkSmsBdProvider::class, '{"status_code":202,"message_id":789}', '789', null],
    'esms integer id and string cost' => [EsmsProvider::class, '{"status":"success","data":{"message_id":12,"cost":"0.35"}}', '12', 0.35],
    'esms integer uid and unreadable cost' => [EsmsProvider::class, '{"status":"success","data":{"uid":13,"cost":"free"}}', '13', null],
    'bulksmsbd code' => [BulkSmsBdProvider::class, '202', null, null],
    'bulksmsbd words and code' => [BulkSmsBdProvider::class, 'SMS Submitted Successfully 202', null, null],
    'bulksmsbd words' => [BulkSmsBdProvider::class, 'Submitted successfully', null, null],
    'bulksmsbd unicode words' => [BulkSmsBdProvider::class, 'Unicode SMS submitted successfully', null, null],
]);

it('does not take an error reply for a success', function (string $class, string $body, string $code, ?string $reason) {
    $response = bdProvider($class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->isFailed())->toBeTrue()
        ->and($response->getErrorCode())->toBe($code)
        ->and($response->getFailureReason())->toBe($reason);
})->with([
    'alpha text error' => [AlphaSmsProvider::class, '{"error":"Invalid API key"}', 'Invalid API key', null],
    'alpha empty error' => [AlphaSmsProvider::class, '{"error":""}', '', null],
    'bulksmsbd balance with 202' => [BulkSmsBdProvider::class, '1007 balance 202.50', '1007', 'INSUFFICIENT_BALANCE'],
    'bulksmsbd code with unsuccessful' => [BulkSmsBdProvider::class, '1005 unsuccessful', '1005', 'SERVER_ERROR'],
    'bulksmsbd unsuccessful' => [BulkSmsBdProvider::class, 'unsuccessful', 'UNKNOWN_ERROR', null],
    'bulksmsbd date' => [BulkSmsBdProvider::class, 'error on 2026-12-28', 'UNKNOWN_ERROR', null],
    'bulksmsbd bare unlisted code' => [BulkSmsBdProvider::class, '1040', '1040', 'PROVIDER_ERROR'],
    'bulksmsbd unlisted code claiming success' => [BulkSmsBdProvider::class, '1234 SMS submitted successfully', 'UNKNOWN_ERROR', null],
    'bulksmsbd success with not' => [BulkSmsBdProvider::class, 'Not submitted successfully', 'UNKNOWN_ERROR', null],
    'bulksmsbd success with failed' => [BulkSmsBdProvider::class, 'Failed, no success', 'UNKNOWN_ERROR', null],
    'bulksmsbd success with invalid' => [BulkSmsBdProvider::class, 'Invalid request, success false', 'UNKNOWN_ERROR', null],
    'dhorola unlisted code' => [DhorolaSmsProvider::class, '{"response":[{"status":999}]}', '999', null],
    'alpha integer message' => [AlphaSmsProvider::class, '{"error":405,"msg":5}', '405', 'AUTHENTICATION_FAILED'],
    'alpha unlisted code' => [AlphaSmsProvider::class, '{"error":499,"msg":"x"}', '499', null],
    'reve array description' => [ReveSmsProvider::class, '{"Status":"1","StatusDescription":["x"]}', '1', 'PROVIDER_ERROR'],
    'mimsms integer result' => [MimSmsProvider::class, '{"statusCode":"999","responseResult":5}', '999', null],
    'esms array message' => [EsmsProvider::class, '{"status":"error","message":["x"],"error_code":["y"]}', 'unknown', 'PROVIDER_ERROR'],
    'bulksmsbd array error' => [BulkSmsBdProvider::class, '{"error":["x"],"status_code":1001}', '1001', null],
    'dhorola array status' => [DhorolaSmsProvider::class, '{"response":[{"status":["x"]}]}', 'UNKNOWN_ERROR', null],
]);

it('classifies a stated MiMSMS rejection', function (string $code, string $status, string $result, string $reason) {
    $body = json_encode(['statusCode' => $code, 'status' => $status, 'responseResult' => $result]);
    $response = bdProvider(MimSmsProvider::class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->getErrorCode())->toBe($code)->and($response->getFailureReason())->toBe($reason);
})->with([
    'observed wrong key' => ['401', 'Unauthorized', 'Invalid UserName & Password', 'AUTHENTICATION_FAILED'],
    'documented bad number' => ['206', 'Failed', 'Invalid Mobile Number', 'INVALID_PHONE_NUMBER'],
    'balance' => ['206', 'Failed', 'Insufficient Balance', 'INSUFFICIENT_BALANCE'],
    'credit' => ['216', 'Failed', 'You do not have enough credit', 'INSUFFICIENT_BALANCE'],
    'sender' => ['206', 'Failed', 'Invalid Sender Name', 'SENDER_REJECTED'],
    'ip' => ['207', 'Failed', 'Your IP is not allowed', 'AUTHENTICATION_FAILED'],
    'whitelist' => ['207', 'Failed', 'Please whitelist your server', 'AUTHENTICATION_FAILED'],
    'other' => ['206', 'Failed', 'Something else', 'PROVIDER_ERROR'],
]);

it('classifies a stated eSMS rejection', function (string $message, string $reason) {
    $body = json_encode(['status' => 'error', 'message' => $message]);
    $response = bdProvider(EsmsProvider::class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->getErrorCode())->toBe('unknown')->and($response->getFailureReason())->toBe($reason);
})->with([
    'observed' => ['Unauthenticated.', 'AUTHENTICATION_FAILED'],
    'unauthorized' => ['Unauthorized', 'AUTHENTICATION_FAILED'],
    'balance' => ['Insufficient balance', 'INSUFFICIENT_BALANCE'],
    'credit' => ['Not enough credit', 'INSUFFICIENT_BALANCE'],
    'sms unit' => ['You do not have sufficient SMS units', 'INSUFFICIENT_BALANCE'],
    'other' => ['Sender ID is not authorised for this account', 'PROVIDER_ERROR'],
]);

it('reads MiMSMS rejection text without guessing', function (string $code, string $result, ?string $reason) {
    $body = json_encode(['statusCode' => $code, 'status' => 'Failed', 'responseResult' => $result]);
    $response = bdProvider(MimSmsProvider::class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->isFailed())->toBeTrue()->and($response->getFailureReason())->toBe($reason);
})->with([
    'unauthorized sender' => ['206', 'Unauthorized sender ID', 'SENDER_REJECTED'],
    'credit card' => ['206', 'No credit card offers allowed in message', 'PROVIDER_ERROR'],
    'unit price' => ['206', 'No unit price for this operator', 'PROVIDER_ERROR'],
    'units exceeded' => ['206', 'SMS units exceeded', 'PROVIDER_ERROR'],
    'sender before mobile' => ['206', 'Invalid sender for this mobile operator', 'SENDER_REJECTED'],
    'too many units' => ['206', 'Message exceeds 5 SMS units', 'PROVIDER_ERROR'],
    'blocked word' => ['206', 'blocked word: credit', 'PROVIDER_ERROR'],
    'not charged' => ['206', 'Invalid recipient, your balance was not charged', 'PROVIDER_ERROR'],
    'url whitelist' => ['206', 'URL in message is not whitelisted', 'PROVIDER_ERROR'],
    'number whitelist' => ['206', 'Mobile number is not whitelisted', 'PROVIDER_ERROR'],
    'domain whitelist' => ['206', 'Domain is not whitelisted', 'AUTHENTICATION_FAILED'],
    'low balance' => ['206', 'Low balance', 'INSUFFICIENT_BALANCE'],
    'timeout text' => ['206', 'Request timeout', 'TIMEOUT'],
    'code 408' => ['408', 'x', 'TIMEOUT'],
    'code 504' => ['504', 'x', 'TIMEOUT'],
    'code 500' => ['500', 'x', 'SERVER_ERROR'],
    'unknown status' => ['206', 'Delivery status unknown', null],
]);

it('reads eSMS rejection text without guessing', function (array $reply, ?string $reason) {
    $body = json_encode(['status' => 'error', ...$reply]);
    $response = bdProvider(EsmsProvider::class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->isFailed())->toBeTrue()->and($response->getFailureReason())->toBe($reason);
})->with([
    'unauthorized sender' => [['message' => 'Unauthorized sender ID'], 'PROVIDER_ERROR'],
    'credit card' => [['message' => 'No credit card offers allowed in message'], 'PROVIDER_ERROR'],
    'unit price' => [['message' => 'No unit price for this operator'], 'PROVIDER_ERROR'],
    'units exceeded' => [['message' => 'SMS units exceeded'], 'PROVIDER_ERROR'],
    'too many units' => [['message' => 'Message exceeds 5 SMS units'], 'PROVIDER_ERROR'],
    'blocked word' => [['message' => 'blocked word: credit'], 'PROVIDER_ERROR'],
    'not charged' => [['message' => 'Invalid recipient, your balance was not charged'], 'PROVIDER_ERROR'],
    'unauthenticated with punctuation' => [['message' => ' Unauthorized! '], 'AUTHENTICATION_FAILED'],
    'low balance' => [['message' => 'Your balance is low'], 'INSUFFICIENT_BALANCE'],
    'no balance' => [['message' => 'No SMS balance'], 'INSUFFICIENT_BALANCE'],
    'not enough' => [['message' => 'SMS unit is not enough'], 'INSUFFICIENT_BALANCE'],
    'not sufficient' => [['message' => 'Balance is not sufficient'], 'INSUFFICIENT_BALANCE'],
    'expired balance' => [['message' => 'Your balance has expired'], 'INSUFFICIENT_BALANCE'],
    'exceeded balance' => [['message' => 'You have exceeded your balance'], 'INSUFFICIENT_BALANCE'],
    'timeout text' => [['message' => 'Gateway timed out'], 'TIMEOUT'],
    'code 408' => [['message' => 'x', 'error_code' => 408], 'TIMEOUT'],
    'code 504' => [['message' => 'x', 'error_code' => '504'], 'TIMEOUT'],
    'code 500' => [['message' => 'x', 'error_code' => 500], 'SERVER_ERROR'],
    'code 503' => [['message' => 'x', 'error_code' => 503], 'SERVER_ERROR'],
    'unknown status' => [['message' => 'SMS status is unknown'], null],
    'unknown status with timeout' => [['message' => 'Request timeout, delivery status unknown', 'error_code' => 504], null],
]);

it('keeps a configured error_codes entry over the eSMS and MiMSMS reading', function (string $class, string $body, string $code) {
    $response = bdProvider($class, ['error_codes' => [$code => 'SENDER_REJECTED']], new Response(200, [], $body))
        ->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->getFailureReason())->toBe('SENDER_REJECTED');
})->with([
    'esms' => [EsmsProvider::class, '{"status":"error","message":"Unauthenticated."}', 'unknown'],
    'mimsms' => [MimSmsProvider::class, '{"statusCode":"401","status":"Unauthorized"}', '401'],
]);

it('leaves a reply without the documented rejection form unclassified', function (string $class, string $body) {
    $response = bdProvider($class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->isFailed())->toBeTrue()->and($response->getFailureReason())->toBeNull();
})->with([
    'mimsms no status' => [MimSmsProvider::class, '{"statusCode":"206","responseResult":"Insufficient Balance"}'],
    'mimsms other status' => [MimSmsProvider::class, '{"statusCode":"206","status":"Pending"}'],
    'mimsms 200 failed' => [MimSmsProvider::class, '{"statusCode":"200","status":"Failed"}'],
    'mimsms text code' => [MimSmsProvider::class, '{"statusCode":"x","status":"Failed"}'],
    'esms other status' => [EsmsProvider::class, '{"status":"queued","message":"Insufficient balance"}'],
    'esms no status' => [EsmsProvider::class, '{"message":"Unauthenticated."}'],
]);

it('moves to the backup on a stated MiMSMS rejection only', function (string $body, bool $moves) {
    app('textify.manager')->extend('primary', bdProvider(MimSmsProvider::class, [], new Response(200, [], $body)));
    app('textify.manager')->extend('backup', bdProvider(AlphaSmsProvider::class, [], new Response(200, [], '{"error":0}')));

    $response = Textify::via('primary')->fallback('backup')->send('01712345678', 'Hi');

    expect($response->isSuccessful())->toBe($moves);
})->with([
    'insufficient balance' => ['{"statusCode":"206","status":"Failed","responseResult":"Insufficient Balance"}', true],
    'unreadable' => ['<html>busy</html>', false],
]);

it('reads a BulkSMSBD JSON reply by response_code', function (string $body, bool $success, ?string $code, ?string $error, ?string $reason) {
    $response = bdProvider(BulkSmsBdProvider::class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->isSuccessful())->toBe($success)
        ->and($response->getErrorCode())->toBe($code)
        ->and($response->getErrorMessage())->toBe($error)
        ->and($response->getFailureReason())->toBe($reason);
})->with([
    'integer success' => ['{"response_code":202,"message_id":5,"success_message":"SMS Submitted Successfully","error_message":""}', true, null, null, null],
    'string success' => ['{"response_code":"202"}', true, null, null, null],
    'success over status_code' => ['{"response_code":202,"status_code":1005}', true, null, null, null],
    'error list' => ['{"response_code":1003,"error_message":["The api key field is required."]}', false, '1003', 'The api key field is required.', 'PROVIDER_ERROR'],
    'error text' => ['{"response_code":"1011","error_message":"User Id not found"}', false, '1011', 'User Id not found', 'AUTHENTICATION_FAILED'],
    'error without text' => ['{"response_code":1007,"error_message":""}', false, '1007', 'Balance Insufficient', 'INSUFFICIENT_BALANCE'],
    'unlisted without text' => ['{"response_code":1999}', false, '1999', 'Unknown error occurred', 'PROVIDER_ERROR'],
    'observed empty request' => ['{"response_code":1003,"success_message":"","error_message":"Please Required all fields, or Contact Your System Administrator"}', false, '1003', 'Please Required all fields, or Contact Your System Administrator', 'PROVIDER_ERROR'],
    'odd types' => ['{"response_code":["x"],"error_message":[["y"]]}', false, 'UNKNOWN_ERROR', 'Unknown error occurred', null],
]);

it('returns the balance from a readable reply', function (string $class, string $body, float $balance) {
    expect(bdProvider($class, [], new Response(200, [], $body))->getBalance())->toBe($balance);
})->with([
    'alpha' => [AlphaSmsProvider::class, '{"error":0,"data":{"balance":"12.50"}}', 12.5],
    'alpha zero' => [AlphaSmsProvider::class, '{"error":"0","data":{"balance":0}}', 0.0],
    'mimsms string status' => [MimSmsProvider::class, '{"statusCode":"200","responseResult":"500.25"}', 500.25],
    'mimsms integer status' => [MimSmsProvider::class, '{"statusCode":200,"responseResult":500.25}', 500.25],
    'dhorola string' => [DhorolaSmsProvider::class, '{"response":"250.5"}', 250.5],
    'dhorola number' => [DhorolaSmsProvider::class, '{"response":250.5}', 250.5],
    'bulksmsbd json' => [BulkSmsBdProvider::class, '{"response_code":202,"balance":"99.5"}', 99.5],
    'bulksmsbd json zero' => [BulkSmsBdProvider::class, '{"balance":0}', 0.0],
    'bulksmsbd plain' => [BulkSmsBdProvider::class, " 1500.00\n", 1500.0],
    'reve' => [ReveSmsProvider::class, "100.50\n", 100.5],
    'reve zero' => [ReveSmsProvider::class, '0', 0.0],
]);

it('throws when the balance cannot be read', function (string $class, int $status, string $body) {
    $provider = bdProvider($class, [], new Response($status, [], $body));

    expect(fn () => $provider->getBalance())->toThrow(TextifyException::class, 'balance');
})->with([
    'alpha http 401' => [AlphaSmsProvider::class, 401, ''],
    'alpha error' => [AlphaSmsProvider::class, 200, '{"error":405,"msg":"Invalid key"}'],
    'alpha text error' => [AlphaSmsProvider::class, 200, '{"error":"bad","data":{"balance":1}}'],
    'alpha no balance' => [AlphaSmsProvider::class, 200, '{"error":0,"data":{}}'],
    'mimsms http 500' => [MimSmsProvider::class, 500, ''],
    'mimsms error' => [MimSmsProvider::class, 200, '{"statusCode":"401","responseResult":"5"}'],
    'mimsms words' => [MimSmsProvider::class, 200, '{"statusCode":"200","responseResult":"failed"}'],
    'dhorola auth' => [DhorolaSmsProvider::class, 200, '{"response":"Authentication Failure"}'],
    'dhorola status list' => [DhorolaSmsProvider::class, 200, '{"response":[{"status":106}]}'],
    'dhorola http 500' => [DhorolaSmsProvider::class, 500, ''],
    'bulksmsbd response code' => [BulkSmsBdProvider::class, 200, '{"response_code":1011,"error_message":"User Id not found"}'],
    'bulksmsbd text balance' => [BulkSmsBdProvider::class, 200, '{"balance":"1,234.50"}'],
    'bulksmsbd bare code' => [BulkSmsBdProvider::class, 200, '1032'],
    'bulksmsbd html' => [BulkSmsBdProvider::class, 200, '<h1>Error 503</h1>'],
    'bulksmsbd http 500' => [BulkSmsBdProvider::class, 500, ''],
    'reve html' => [ReveSmsProvider::class, 200, '<h1>Error 503</h1>'],
    'reve empty' => [ReveSmsProvider::class, 200, ''],
    'reve http 500' => [ReveSmsProvider::class, 500, ''],
    'esms has no balance call' => [EsmsProvider::class, 200, '1'],
]);

it('keeps the key out of a balance error', function (string $class) {
    $provider = bdProvider($class, ['api_key' => 'FAKEKEY123'], new Response(200));
    (new ReflectionProperty($provider, 'client'))->setValue($provider, new Client(['handler' => HandlerStack::create(new MockHandler([
        new RuntimeException('cURL error 7 for https://sms.test/balance?api_key=FAKEKEY123'),
    ]))]));

    expect(fn () => $provider->getBalance())->toThrow(function (TextifyException $e) {
        expect($e->getMessage())->toContain('https://sms.test/balance')->not->toContain('FAKEKEY123')
            ->and($e->getPrevious())->toBeNull();
    });
})->with([AlphaSmsProvider::class, BulkSmsBdProvider::class, DhorolaSmsProvider::class, MimSmsProvider::class, ReveSmsProvider::class]);

it('asks REVE for the balance on balance_uri', function () {
    $mock = new MockHandler([new Response(200, [], '1')]);
    $provider = new ReveSmsProvider([...bdConfig(), 'balance_uri' => 'http://balance.test:8080/ignored/']);
    (new ReflectionProperty($provider, 'client'))->setValue($provider, new Client(['handler' => HandlerStack::create($mock), 'base_uri' => 'http://send.test']));

    $provider->getBalance();

    expect((string) $mock->getLastRequest()->getUri())->toBe('http://balance.test:8080/sms/smsConfiguration/smsClientBalance.jsp?client=c');
});

it('asks REVE for the balance over https by default', function (array $config) {
    $mock = new MockHandler([new Response(200, [], '1')]);
    $provider = new ReveSmsProvider([...bdConfig(), ...$config]);
    (new ReflectionProperty($provider, 'client'))->setValue($provider, new Client(['handler' => HandlerStack::create($mock)]));

    $provider->getBalance();

    expect((string) $mock->getLastRequest()->getUri())->toBe('https://smpp.revesms.com/sms/smsConfiguration/smsClientBalance.jsp?client=c');
})->with([
    'no balance_uri' => [[]],
    'package config' => fn () => ['balance_uri' => (require __DIR__.'/../config/textify.php')['providers']['revesms']['balance_uri']],
]);

it('adds the leading zero to a ten digit number', function (string $class, string $expected) {
    $provider = new $class(bdConfig());

    expect($provider->formatPhoneNumber('1712345678'))->toBe($expected)
        ->and($provider->validatePhoneNumber('1712345678'))->toBeTrue();
})->with([
    [AlphaSmsProvider::class, '01712345678'],
    [MimSmsProvider::class, '8801712345678'],
    [EsmsProvider::class, '01712345678'],
    [ReveSmsProvider::class, '01712345678'],
    [SasBulkSmsProvider::class, '8801712345678'],
]);

it('does not call a failed status lookup a failed SMS', function (string $class, string $status, string $expected) {
    $provider = bdProvider($class, [], new Response(200, [], $status));

    expect($provider->getDeliveryStatus('1'))->toBe($expected);
})->with([ReveSmsProvider::class, SasBulkSmsProvider::class])->with([
    ['{"Status":"108"}', 'unknown'],
    ['{"Status":"109"}', 'unknown'],
    ['{"Status":101}', 'unknown'],
    ['{"Status":"-42"}', 'unknown'],
    ['{"Status":["x"]}', 'unknown'],
    ['{"Status":"1"}', 'failed'],
    ['{"Status":0}', 'delivered'],
]);

it('reads a delivery status of any scalar type', function (string $class, string $body, string $expected) {
    expect(bdProvider($class, [], new Response(200, [], $body))->getDeliveryStatus('1'))->toBe($expected);
})->with([
    'esms integer' => [EsmsProvider::class, '{"status":"success","data":{"status":1}}', '1'],
    'esms array' => [EsmsProvider::class, '{"status":"success","data":{"status":["x"]}}', 'unknown'],
    'alpha integer request' => [AlphaSmsProvider::class, '{"error":0,"data":{"request_status":1}}', '1'],
    'alpha integer recipient' => [AlphaSmsProvider::class, '{"error":0,"data":{"recipients":[{"status":2}]}}', '2'],
    'alpha array' => [AlphaSmsProvider::class, '{"error":0,"data":{"request_status":["x"]}}', 'unknown'],
    'alpha text' => [AlphaSmsProvider::class, '{"error":0,"data":{"request_status":"Complete"}}', 'complete'],
]);

it('uses the default sender when the configured one is blank', function (string $class, string $field, string $default, string $sender) {
    $mock = new MockHandler([new Response(200, [], '{}')]);
    $provider = new $class([...bdConfig(), 'sender_id' => $sender]);
    (new ReflectionProperty($provider, 'client'))->setValue($provider, new Client(['handler' => HandlerStack::create($mock)]));

    $provider->send(new TextifyMessage('01712345678', 'Hi'));
    parse_str((string) $mock->getLastRequest()->getBody(), $form);
    $body = json_decode((string) $mock->getLastRequest()->getBody(), true) ?? $form;

    expect($body[$field])->toBe($default);
})->with([
    [ReveSmsProvider::class, 'callerID', 'REVESMS'],
    [SasBulkSmsProvider::class, 'callerID', '0'],
    [MimSmsProvider::class, 'SenderName', 'MiMSMS'],
])->with(['', '  ']);

it('posts BulkSMSBD requests as form fields', function (Closure $call, string $path, array $fields) {
    $mock = new MockHandler([new Response(200, [], '{"response_code":202,"balance":1}')]);
    $provider = new BulkSmsBdProvider(bdConfig());
    (new ReflectionProperty($provider, 'client'))->setValue($provider, new Client(['handler' => HandlerStack::create($mock), 'base_uri' => 'https://sms.test']));

    $call($provider);
    $request = $mock->getLastRequest();
    parse_str((string) $request->getBody(), $form);

    expect($request->getMethod())->toBe('POST')
        ->and((string) $request->getUri())->toBe('https://sms.test'.$path)
        ->and($form)->toBe($fields);
})->with([
    'send' => [fn ($provider) => $provider->send(new TextifyMessage('01712345678', 'Hi')), '/api/smsapi', ['api_key' => 'k', 'type' => 'text', 'number' => '8801712345678', 'senderid' => 'S', 'message' => 'Hi']],
    'balance' => [fn ($provider) => $provider->getBalance(), '/api/getBalanceApi', ['api_key' => 'k']],
]);

it('describes every listed BulkSMSBD code', function (string $code) {
    $response = bdProvider(BulkSmsBdProvider::class, [], new Response(200, [], '{"response_code":'.$code.'}'))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->getErrorMessage())->not->toBe('Unknown error occurred');
})->with(['1002', '1003', '1005', '1006', '1007', '1011', '1012', '1013', '1014', '1015', '1016', '1017', '1018', '1019', '1020', '1021', '1031', '1032']);

it('keeps an accepted BulkSMSBD text a success', function (string $text) {
    $response = bdProvider(BulkSmsBdProvider::class, [], new Response(200, [], $text))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->isSuccessful())->toBeTrue();
})->with([
    'units left' => ['SMS submitted successfully. 1500 units left'],
    'without masking' => ['SMS sent successfully without masking'],
    'balance like a code' => ['SMS submitted successfully. Balance 1018'],
    'unit used' => ['SMS submitted successfully. 1 unit used'],
    'until' => ['SMS submitted successfully, valid until 2027'],
    'code 202 first' => ['202 SMS submitted, do not reply'],
    'accepted with do not reply' => ['SMS submitted successfully. ID 1500. Do not reply'],
    'do not reply' => ['Submitted successfully. Do not reply'],
    'ref no' => ['Submitted successfully, ref no 5'],
    'ref no with a code' => ['Submitted successfully, ref no. 1007'],
]);

it('reads a BulkSMSBD text rejection only when the SMS certainly did not go out', function (string $text, string $code, ?string $reason) {
    $response = bdProvider(BulkSmsBdProvider::class, [], new Response(200, [], $text))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->isFailed())->toBeTrue()
        ->and($response->getErrorCode())->toBe($code)
        ->and($response->getFailureReason())->toBe($reason);
})->with([
    'sent' => ['1500 SMS sent, do not reply', 'UNKNOWN_ERROR', null],
    'queued' => ['1234 queued, do not reply', 'UNKNOWN_ERROR', null],
    'listed code sent' => ['1007 SMS sent', 'UNKNOWN_ERROR', null],
    'listed code accepted' => ['1018 message accepted', 'UNKNOWN_ERROR', null],
    'listed code delivered' => ['1007 delivered', 'UNKNOWN_ERROR', null],
    'not sent' => ['1002 not sent', '1002', 'SENDER_REJECTED'],
    'no SMS' => ['No SMS submitted successfully', 'UNKNOWN_ERROR', null],
    'success no' => ['Success: no', 'UNKNOWN_ERROR', null],
    'prefix without colon' => ['Error 1007', '1007', 'INSUFFICIENT_BALANCE'],
    'prefix two words' => ['Error Code: 1007', '1007', 'INSUFFICIENT_BALANCE'],
    'prefix lower case' => ['error code 1007', '1007', 'INSUFFICIENT_BALANCE'],
    'listed server code timeout' => ['1005 error: request timed out', '1005', 'TIMEOUT'],
    'listed code claiming success' => ['1018 SMS submitted successfully', 'UNKNOWN_ERROR', null],
    'listed code claiming submission' => ['1007 SMS submitted', 'UNKNOWN_ERROR', null],
    'code later in the text' => ['Failed, reference 1007', 'UNKNOWN_ERROR', null],
    'not submitted 202' => ['Not submitted 202', 'UNKNOWN_ERROR', null],
    'denied 202' => ['Access denied 202', 'UNKNOWN_ERROR', null],
    'error prefix' => ['Error: 1007', '1007', 'INSUFFICIENT_BALANCE'],
    'code prefix' => ['Code: 1040 rejected', '1040', 'PROVIDER_ERROR'],
    'listed not submitted' => ['1002 sender id wrong, SMS not submitted', '1002', 'SENDER_REJECTED'],
    'unlisted timeout' => ['1040 error: request timed out', '1040', 'TIMEOUT'],
    'unlisted unknown status' => ['1040 error: status unknown', '1040', null],
    'cannot' => ['Cannot be submitted successfully', 'UNKNOWN_ERROR', null],
    'never' => ['SMS was never successfully sent', 'UNKNOWN_ERROR', null],
    'without' => ['Without success', 'UNKNOWN_ERROR', null],
    'success false' => ['success false', 'UNKNOWN_ERROR', null],
    'success none' => ['Success: none', 'UNKNOWN_ERROR', null],
    'server error with unknown status' => ['1005 error: status unknown', '1005', 'UNCONFIRMED'],
    'unknown status only' => ['1005 status unknown', '1005', 'UNCONFIRMED'],
    'without masking' => ['1040 SMS processed without masking', '1040', null],
    'none pending' => ['1040 messages in process, none pending', '1040', null],
    'cannot be delivered' => ['1040 cannot be delivered', '1040', null],
]);

it('reads BulkSMSBD code 1005 with an unknown status as unconfirmed', function (array $reply) {
    $body = json_encode($reply);
    $response = bdProvider(BulkSmsBdProvider::class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->getFailureReason())->toBe('UNCONFIRMED');
})->with([
    'error_message' => [['response_code' => 1005, 'error_message' => 'Status unknown']],
    'message' => [['response_code' => 1005, 'message' => 'Status unknown']],
    'error' => [['response_code' => 1005, 'error' => 'Status unknown']],
    'status_code' => [['status_code' => 1005, 'error_message' => 'Status unknown']],
    'code' => [['code' => 1005, 'message' => 'Status unknown']],
]);

it('reads an unlisted BulkSMSBD JSON code by its text', function (string $text, ?string $reason) {
    $body = json_encode(['response_code' => 1040, 'error_message' => $text]);
    $response = bdProvider(BulkSmsBdProvider::class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->getFailureReason())->toBe($reason);
})->with([
    ['Gateway timeout', 'TIMEOUT'],
    ['SMS status unknown', null],
]);

it('reads a BulkSMSBD JSON 1005 timeout as a timeout', function () {
    $body = '{"response_code":1005,"error_message":"Request timed out"}';
    $response = bdProvider(BulkSmsBdProvider::class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->getFailureReason())->toBe('TIMEOUT');
});

it('keeps the BulkSMSBD POST body across a redirect', function (Closure $call) {
    $history = [];
    $stack = HandlerStack::create(new MockHandler([
        new Response(301, ['Location' => 'https://sms.test/moved']),
        new Response(200, [], '{"response_code":202,"balance":1}'),
    ]));
    $stack->push(Middleware::history($history));
    $provider = new BulkSmsBdProvider(bdConfig());
    (new ReflectionProperty($provider, 'client'))->setValue($provider, new Client(['handler' => $stack, 'base_uri' => 'http://sms.test']));

    $call($provider);

    expect($history)->toHaveCount(2)
        ->and($history[1]['request']->getMethod())->toBe('POST')
        ->and((string) $history[1]['request']->getBody())->toBe((string) $history[0]['request']->getBody())->not->toBe('');
})->with([
    'send' => [fn ($provider) => $provider->send(new TextifyMessage('01712345678', 'Hi'))],
    'balance' => [fn ($provider) => $provider->getBalance()],
]);

it('posts a Bangla text with & and + unchanged', function () {
    $mock = new MockHandler([new Response(200, [], '{"response_code":202}')]);
    $provider = new BulkSmsBdProvider(bdConfig());
    (new ReflectionProperty($provider, 'client'))->setValue($provider, new Client(['handler' => HandlerStack::create($mock)]));

    $provider->send(new TextifyMessage('01712345678', 'আপনার বিল ৫০০+ & ভ্যাট'));
    parse_str((string) $mock->getLastRequest()->getBody(), $form);

    expect($form['message'])->toBe('আপনার বিল ৫০০+ & ভ্যাট')->and($form)->toHaveCount(5);
});

it('takes only a 100x to 103x number as a BulkSMSBD error code', function (string $body) {
    expect(bdProvider(BulkSmsBdProvider::class, [], new Response(200, [], $body))->getBalance())->toBe((float) $body);
})->with(['1500', '1040', '1999']);

it('names a bare BulkSMSBD error code', function () {
    $provider = bdProvider(BulkSmsBdProvider::class, [], new Response(200, [], '1011'));

    expect(fn () => $provider->getBalance())->toThrow(TextifyException::class, 'User Id not found');
});
