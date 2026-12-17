<?php

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';

$startedMarker = $argv[1];
$releaseMarker = $argv[2];
$requestData = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$application = require dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'app.php';
$kernel = $application->make(HttpKernel::class);
$kernel->bootstrap();

$forUpdateCount = 0;
DB::listen(function (QueryExecuted $query) use (&$forUpdateCount): void {
    if (str_contains(strtolower($query->sql), 'for update')) {
        $forUpdateCount++;
    }
});

touch($startedMarker);
$deadline = microtime(true) + 15;
while (! is_file($releaseMarker) && microtime(true) < $deadline) {
    usleep(20_000);
}
if (! is_file($releaseMarker)) {
    fwrite(STDERR, 'Request barrier timed out.');
    exit(2);
}

file_put_contents($startedMarker.'.request', '1');
$request = Request::create(
    $requestData['path'],
    'POST',
    [],
    [],
    [],
    [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$requestData['token'],
    ],
);

$response = $kernel->handle($request);
$body = json_decode((string) $response->getContent(), true);
$kernel->terminate($request, $response);

fwrite(STDOUT, json_encode([
    'status' => $response->getStatusCode(),
    'body' => $body,
    'for_update_count' => $forUpdateCount,
], JSON_THROW_ON_ERROR).PHP_EOL);
