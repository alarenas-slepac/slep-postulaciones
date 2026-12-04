<?php

use App\Models\CarpetaFuncionaria;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

[$script, $directory, $worker] = $argv;
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$request = Request::create('/api/v1/carpetas-funcionarias', 'POST', server: [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.$input['token'],
], content: json_encode($input['datos'], JSON_THROW_ON_ERROR));
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->instance('request', $request);
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$conn = DB::connection();
$database = $conn->getDatabaseName();
$isolated = $conn->getDriverName() === 'sqlite'
    ? $database === $directory.'/carpetas.sqlite'
    : $conn->getConfig('host') === '127.0.0.1' && preg_match('/^sga_carpetas_prueba_[a-f0-9]{32}$/D', $database);
if (!$app->environment('testing') || !$isolated || !in_array($worker, ['1', '2'], true)) {
    throw new RuntimeException('La prueba requiere una conexión aislada.');
}
if ($conn->getDriverName() === 'sqlite') {
    $conn->statement('PRAGMA busy_timeout = 10000');
}
Carbon::setTestNow($input['fecha']);

// Ambas peticiones deben llegar al INSERT antes de que alguna pueda continuar.
CarpetaFuncionaria::creating(function () use ($directory, $worker): void {
    touch($directory.'/lista-'.$worker);
    $otra = $directory.'/lista-'.($worker === '1' ? '2' : '1');
    $deadline = microtime(true) + 10;
    while (!is_file($otra)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('La otra petición no llegó a la barrera.');
        }
        clearstatcache(true, $otra);
        usleep(10_000);
    }
});

$response = $kernel->handle($request);
$data = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
echo json_encode([
    'status' => $response->getStatusCode(),
    'id' => $data['id'] ?? null,
    'vinculos' => count($data['vinculos'] ?? []),
], JSON_THROW_ON_ERROR);
$kernel->terminate($request, $response);
