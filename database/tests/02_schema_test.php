<?php
declare(strict_types=1);

return function (TestRunner $t): void {
    $t->section('02. Estructura, tablas, claves e índices');

    $pdo = Database::connection();
    $db = Database::databaseName();

    $expectedTables = [
        'usuarios', 'artistas', 'albumes', 'archivos_musica', 'musicas',
        'playlists', 'playlist_musicas', 'favoritos', 'historial_reproduccion',
        'configuraciones_usuario', 'sesiones', 'notificaciones', 'cache_api', 'letras',
        'php_sesiones', 'upload_sessions', 'upload_chunks',
    ];

    $stmt = $pdo->prepare(
        "SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = :db AND TABLE_TYPE = 'BASE TABLE'
         ORDER BY TABLE_NAME"
    );
    $stmt->execute([':db' => $db]);
    $tables = $stmt->fetchAll();
    $tableNames = array_column($tables, 'TABLE_NAME');
    $tableCount = count($tables);

    echo "  Tablas encontradas: {$tableCount}\n";
    $t->assertSame(17, $tableCount, 'Se crearon exactamente 17 tablas base.');

    foreach ($expectedTables as $table) {
        $t->assertTrue(in_array($table, $tableNames, true), "Existe la tabla {$table}.");
    }

    foreach ($tables as $table) {
        $t->assertSame('INNODB', strtoupper((string) $table['ENGINE']), "La tabla {$table['TABLE_NAME']} usa InnoDB.");
        $t->assertSame('utf8mb4_unicode_ci', (string) $table['TABLE_COLLATION'], "La tabla {$table['TABLE_NAME']} usa utf8mb4_unicode_ci.");
    }

    // Claves primarias. Todas usan una columna salvo las tablas de subida
    // fragmentada, cuya PK compuesta es intencional (ver schema.sql).
    $expectedPrimaryKeys = array_fill_keys($expectedTables, 1);
    $expectedPrimaryKeys['upload_sessions'] = 2; // (usuario_id, upload_id)
    $expectedPrimaryKeys['upload_chunks'] = 3;    // (usuario_id, upload_id, idx)

    $stmt = $pdo->prepare(
        "SELECT TABLE_NAME, COUNT(*) AS pk_columns
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = :db AND INDEX_NAME = 'PRIMARY'
         GROUP BY TABLE_NAME"
    );
    $stmt->execute([':db' => $db]);
    $primaryKeys = [];
    foreach ($stmt->fetchAll() as $row) {
        $primaryKeys[(string) $row['TABLE_NAME']] = (int) $row['pk_columns'];
    }
    foreach ($expectedPrimaryKeys as $table => $expectedColumns) {
        $t->assertSame($expectedColumns, $primaryKeys[$table] ?? 0, "La tabla {$table} tiene clave primaria.");
    }

    // Claves foráneas esperadas y reglas referenciales.
    $expectedForeignKeys = [
        'albumes.artista_id' => ['artistas', 'id', 'RESTRICT', 'CASCADE'],
        'archivos_musica.usuario_id' => ['usuarios', 'id', 'CASCADE', 'CASCADE'],
        'musicas.usuario_id' => ['usuarios', 'id', 'CASCADE', 'CASCADE'],
        'musicas.artista_id' => ['artistas', 'id', 'SET NULL', 'CASCADE'],
        'musicas.album_id' => ['albumes', 'id', 'SET NULL', 'CASCADE'],
        'musicas.archivo_id' => ['archivos_musica', 'id', 'SET NULL', 'CASCADE'],
        'playlists.usuario_id' => ['usuarios', 'id', 'CASCADE', 'CASCADE'],
        'playlist_musicas.playlist_id' => ['playlists', 'id', 'CASCADE', 'CASCADE'],
        'playlist_musicas.musica_id' => ['musicas', 'id', 'CASCADE', 'CASCADE'],
        'favoritos.usuario_id' => ['usuarios', 'id', 'CASCADE', 'CASCADE'],
        'favoritos.musica_id' => ['musicas', 'id', 'CASCADE', 'CASCADE'],
        'historial_reproduccion.usuario_id' => ['usuarios', 'id', 'CASCADE', 'CASCADE'],
        'historial_reproduccion.musica_id' => ['musicas', 'id', 'CASCADE', 'CASCADE'],
        'configuraciones_usuario.usuario_id' => ['usuarios', 'id', 'CASCADE', 'CASCADE'],
        'sesiones.usuario_id' => ['usuarios', 'id', 'CASCADE', 'CASCADE'],
        'notificaciones.usuario_id' => ['usuarios', 'id', 'CASCADE', 'CASCADE'],
        'letras.musica_id' => ['musicas', 'id', 'CASCADE', 'CASCADE'],
        'upload_sessions.usuario_id' => ['usuarios', 'id', 'CASCADE', 'CASCADE'],
        'upload_chunks.usuario_id' => ['upload_sessions', 'usuario_id', 'CASCADE', 'CASCADE'],
        'upload_chunks.upload_id' => ['upload_sessions', 'upload_id', 'CASCADE', 'CASCADE'],
    ];

    $stmt = $pdo->prepare(
        "SELECT kcu.TABLE_NAME, kcu.COLUMN_NAME, kcu.REFERENCED_TABLE_NAME,
                kcu.REFERENCED_COLUMN_NAME, rc.DELETE_RULE, rc.UPDATE_RULE
         FROM information_schema.KEY_COLUMN_USAGE kcu
         INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
             ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
            AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
            AND rc.TABLE_NAME = kcu.TABLE_NAME
         WHERE kcu.TABLE_SCHEMA = :db AND kcu.REFERENCED_TABLE_NAME IS NOT NULL"
    );
    $stmt->execute([':db' => $db]);
    $foreignKeys = [];
    foreach ($stmt->fetchAll() as $row) {
        $key = $row['TABLE_NAME'] . '.' . $row['COLUMN_NAME'];
        $foreignKeys[$key] = [
            $row['REFERENCED_TABLE_NAME'],
            $row['REFERENCED_COLUMN_NAME'],
            strtoupper((string) $row['DELETE_RULE']),
            strtoupper((string) $row['UPDATE_RULE']),
        ];
    }

    $t->assertSame(count($expectedForeignKeys), count($foreignKeys), 'Se crearon todas las claves foráneas esperadas (20).');
    foreach ($expectedForeignKeys as $key => $expected) {
        $t->assertSame($expected, $foreignKeys[$key] ?? null, "Clave foránea y reglas correctas en {$key}.");
    }

    // Índices clave.
    $expectedIndexes = [
        'uq_usuarios_username', 'uq_usuarios_email', 'uq_archivos_nombre_interno',
        'uq_archivos_usuario_checksum', 'idx_archivos_usuario', 'uq_musicas_archivo',
        'idx_musicas_usuario', 'idx_musicas_artista', 'idx_musicas_album',
        'idx_musicas_genero', 'idx_musicas_origen', 'uq_playlist_musica',
        'idx_pm_playlist_posicion', 'uq_favoritos_usuario_musica',
        'idx_hist_usuario_fecha', 'idx_hist_usuario_musica', 'uq_config_usuario',
        'uq_cache_proveedor_clave', 'uq_letras_musica_fuente',
        'idx_upload_sessions_created',
    ];
    $stmt = $pdo->prepare(
        "SELECT DISTINCT TABLE_NAME, INDEX_NAME
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = :db"
    );
    $stmt->execute([':db' => $db]);
    $indexNames = [];
    foreach ($stmt->fetchAll() as $row) {
        $indexNames[(string) $row['INDEX_NAME']] = (string) $row['TABLE_NAME'];
    }
    foreach ($expectedIndexes as $index) {
        $t->assertTrue(isset($indexNames[$index]), "Existe el índice {$index}.");
    }

    // Tipos de columnas críticos.
    $stmt = $pdo->prepare(
        "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = :db
           AND ((TABLE_NAME = 'archivos_musica' AND COLUMN_NAME = 'contenido')
             OR (TABLE_NAME = 'configuraciones_usuario' AND COLUMN_NAME = 'configuraciones')
             OR (TABLE_NAME = 'musicas' AND COLUMN_NAME = 'origen'))"
    );
    $stmt->execute([':db' => $db]);
    $columns = [];
    foreach ($stmt->fetchAll() as $row) {
        $columns[$row['TABLE_NAME'] . '.' . $row['COLUMN_NAME']] = $row;
    }

    $t->assertSame('longblob', strtolower((string) ($columns['archivos_musica.contenido']['DATA_TYPE'] ?? '')), 'archivos_musica.contenido es LONGBLOB.');
    $t->assertTrue(in_array(strtolower((string) ($columns['configuraciones_usuario.configuraciones']['DATA_TYPE'] ?? '')), ['json', 'longtext'], true), 'configuraciones_usuario.configuraciones admite JSON.');
    $t->assertSame("enum('upload','youtube','local')", strtolower((string) ($columns['musicas.origen']['COLUMN_TYPE'] ?? '')), 'musicas.origen distingue upload, youtube y local.');

    // Restricciones CHECK. TiDB Serverless acepta el DDL CHECK pero lo
    // descarta: no lo materializa en information_schema ni lo aplica, así que
    // en ese motor se omite la verificación (la validación real la hace la
    // aplicación antes de escribir).
    $isTiDB = TestRunner::isTiDB($pdo);

    if ($isTiDB) {
        $t->skip('Restricciones CHECK: no aplicables en TiDB Serverless (el motor las descarta del DDL).');
    } else {
        $stmt = $pdo->prepare(
            "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = :db AND CONSTRAINT_TYPE = 'CHECK'"
        );
        $stmt->execute([':db' => $db]);
        $checks = array_column($stmt->fetchAll(), 'CONSTRAINT_NAME');
        foreach (['chk_archivos_tamano', 'chk_archivos_checksum', 'chk_musicas_youtube', 'chk_config_json', 'chk_cache_clave'] as $check) {
            $t->assertTrue(in_array($check, $checks, true), "Existe la restricción CHECK {$check}.");
        }
    }

    // Vistas sin contenido binario.
    $stmt = $pdo->prepare("SELECT TABLE_NAME FROM information_schema.VIEWS WHERE TABLE_SCHEMA = :db");
    $stmt->execute([':db' => $db]);
    $views = array_column($stmt->fetchAll(), 'TABLE_NAME');
    $t->assertSame(4, count($views), 'Se crearon las 4 vistas de lectura.');
    foreach (['vw_archivos_musica_meta', 'vw_musicas_biblioteca', 'vw_playlist_contenido', 'vw_historial_detalle'] as $view) {
        $t->assertTrue(in_array($view, $views, true), "Existe la vista {$view}.");
    }

    $stmt = $pdo->prepare(
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = :db AND TABLE_NAME = 'vw_archivos_musica_meta'"
    );
    $stmt->execute([':db' => $db]);
    $viewColumns = array_column($stmt->fetchAll(), 'COLUMN_NAME');
    $t->assertTrue(!in_array('contenido', $viewColumns, true), 'La vista de metadatos no expone la columna contenido.');

    // El historial no debe tener un índice único que impida eventos repetidos.
    $stmt = $pdo->prepare(
        "SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS columnas
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = :db AND TABLE_NAME = 'historial_reproduccion' AND NON_UNIQUE = 0
         GROUP BY INDEX_NAME"
    );
    $stmt->execute([':db' => $db]);
    $uniqueHistory = $stmt->fetchAll();
    $blocked = false;
    foreach ($uniqueHistory as $index) {
        if ($index['INDEX_NAME'] !== 'PRIMARY' && (string) $index['columnas'] === 'musica_id') {
            $blocked = true;
        }
    }
    $t->assertTrue(!$blocked, 'El historial no tiene un índice único por musica_id.');
};
