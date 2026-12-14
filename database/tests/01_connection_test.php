<?php
declare(strict_types=1);

return function (TestRunner $t): void {
    $t->section('01. Conexión PDO y entorno MySQL');

    $pdo = Database::connection();
    $t->assertTrue($pdo instanceof PDO, 'La conexión PDO se creó correctamente.');

    $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    $isTiDB = stripos($version, 'TiDB') !== false;
    $engine = $isTiDB ? 'TiDB' : (str_contains($version, 'MariaDB') ? 'MariaDB' : 'MySQL');
    echo "  Servidor: {$engine} {$version}\n";

    $t->assertTrue(in_array($engine, ['MySQL', 'MariaDB', 'TiDB'], true), 'El motor detectado es MySQL, MariaDB o TiDB.');
    $t->assertTrue(version_compare(PHP_VERSION, '8.0.0', '>='), 'PHP 8.0 o superior está en ejecución.');

    $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $expectedDatabase = Database::databaseName();
    $t->assertSame($expectedDatabase, $database, "La conexión está seleccionando la base de datos {$expectedDatabase}.");

    $charset = (string) $pdo->query('SELECT @@character_set_database')->fetchColumn();
    $collation = (string) $pdo->query('SELECT @@collation_database')->fetchColumn();
    $t->assertSame('utf8mb4', $charset, 'La base de datos usa utf8mb4.');
    $t->assertSame('utf8mb4_unicode_ci', $collation, 'La base de datos usa utf8mb4_unicode_ci.');

    $maxPacket = (int) $pdo->query('SELECT @@max_allowed_packet')->fetchColumn();
    echo '  max_allowed_packet: ' . $maxPacket . " bytes\n";
    $t->assertTrue($maxPacket >= 16 * 1024 * 1024, 'max_allowed_packet permite subir canciones de hasta 10 MiB.');

    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $t->assertSame('mysql', $driver, 'El driver PDO activo es mysql (pdo_mysql).');

    $errmode = $pdo->getAttribute(PDO::ATTR_ERRMODE);
    $t->assertSame(PDO::ERRMODE_EXCEPTION, $errmode, 'PDO está configurado en modo excepciones.');
};
