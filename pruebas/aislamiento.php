<?php
// Prueba de la modificación 3: lo que podría intentar un cliente malicioso.
// Se sube al espacio de un cliente, se abre desde el navegador y se borra.
header('Content-Type: text/plain; charset=utf-8');
while (ob_get_level()) { ob_end_flush(); }  // que se vea todo aunque PHP se pare

function probar($texto, $resultado) {
    echo mb_str_pad($texto, 40) . " " . $resultado . "\n";
}

$yo = posix_getpwuid(posix_geteuid())['name'];
probar('Máquina que ejecuta PHP:', gethostname());
probar('Usuario que ejecuta PHP:', $yo);
probar('memory_limit:', ini_get('memory_limit'));
probar('upload_max_filesize:', ini_get('upload_max_filesize'));
probar('open_basedir:', ini_get('open_basedir'));
echo "\n";

$ficheros = [
    'config.php del cliente libro'  => '/var/www/clientes/libro/config.php',
    'wp-config.php del cliente blog' => '/var/www/clientes/blog/wp-config.php',
    '/etc/passwd de la máquina php'  => '/etc/passwd',
];
foreach ($ficheros as $nombre => $ruta) {
    $ok = @file_get_contents($ruta);
    probar("Leer $nombre:", $ok === false ? 'DENEGADO' : 'leído');
}
probar('Ejecutar comandos (shell_exec):', function_exists('shell_exec') ? 'permitido' : 'DESACTIVADO');
echo "\n";

// Intenta reservar 200 MB de memoria: cabe en premium (256M), no en básico (128M)
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && $e['type'] === E_ERROR) {
        echo "LÍMITE DEL PLAN: " . $e['message'] . "\n";
    }
});
echo mb_str_pad("Reservar 200 MB de memoria:", 40) . " ";
$x = str_repeat('x', 200 * 1024 * 1024);
echo "conseguido\n";
