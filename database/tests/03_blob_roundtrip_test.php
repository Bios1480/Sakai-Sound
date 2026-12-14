<?php
declare(strict_types=1);

return function (TestRunner $t): void {
    $t->section('03. Escritura real, BLOB, relaciones y borrado controlado');

    $pdo = Database::connection();
    $repo = new ArchivoRepository($pdo);

    $suffix = bin2hex(random_bytes(5));
    $username = 'sakai_test_' . $suffix;
    $email = $username . '@example.test';
    $artistName = 'Artista de prueba ' . $suffix;
    $albumTitle = 'Álbum de prueba ' . $suffix;
    $musicTitle = 'Canción de prueba ' . $suffix;
    $playlistName = 'Playlist de prueba ' . $suffix;
    $cacheKey = 'prueba:' . $suffix;
    $sessionId = bin2hex(random_bytes(32));

    $passwordHash = password_hash('Sakai-Test-123!', PASSWORD_DEFAULT);

    $user1 = 0;
    $user2 = 0;
    $artistId = 0;
    $albumId = 0;
    $fileId = 0;
    $music1 = 0;
    $music2 = 0;
    $music3 = 0;
    $playlist1 = 0;
    $playlist2 = 0;
    $favoriteId = 0;
    $history1 = 0;
    $history2 = 0;
    $configId = 0;
    $sessionRow = 0;
    $notificationId = 0;
    $cacheId = 0;
    $lyricId = 0;
    $checksum = '';
    $binary = '';

    $pdo->beginTransaction();

    try {
        // -----------------------------------------------------------------
        // Usuarios
        // -----------------------------------------------------------------
        $insertUser = $pdo->prepare(
            'INSERT INTO usuarios (username, email, password_hash, account_status)
             VALUES (:username, :email, :password_hash, :status)'
        );
        $insertUser->execute([
            ':username' => $username,
            ':email' => $email,
            ':password_hash' => $passwordHash,
            ':status' => 'activo',
        ]);
        $user1 = (int) $pdo->lastInsertId();

        $insertUser->execute([
            ':username' => $username . '_2',
            ':email' => $email . '_2',
            ':password_hash' => $passwordHash,
            ':status' => 'activo',
        ]);
        $user2 = (int) $pdo->lastInsertId();

        $t->assertTrue($user1 > 0 && $user2 > 0, 'Se crearon dos usuarios de prueba.');
        $t->assertTrue(str_starts_with((string) $passwordHash, '$2y$') || str_starts_with((string) $passwordHash, '$argon2'), 'La contraseña se almacena como hash, no en texto plano.');

        $t->assertThrows(function () use ($pdo, $username, $passwordHash): void {
            $stmt = $pdo->prepare('INSERT INTO usuarios (username, email, password_hash) VALUES (?, ?, ?)');
            $stmt->execute([$username, 'otro-' . uniqid() . '@example.test', $passwordHash]);
        }, 'El username único impide cuentas duplicadas.');

        // -----------------------------------------------------------------
        // Artista y álbum
        // -----------------------------------------------------------------
        $stmt = $pdo->prepare('INSERT INTO artistas (nombre, descripcion) VALUES (?, ?)');
        $stmt->execute([$artistName, 'Artista temporal para pruebas de integración.']);
        $artistId = (int) $pdo->lastInsertId();

        $stmt = $pdo->prepare(
            'INSERT INTO albumes (titulo, artista_id, fecha_lanzamiento) VALUES (?, ?, ?)'
        );
        $stmt->execute([$albumTitle, $artistId, '2026-12-09']);
        $albumId = (int) $pdo->lastInsertId();

        $t->assertTrue($artistId > 0 && $albumId > 0, 'Se crearon artista y álbum relacionados.');

        // -----------------------------------------------------------------
        // Archivo binario real en LONGBLOB (1 MB)
        // -----------------------------------------------------------------
        $binary = random_bytes(1024 * 1024);
        $checksum = hash('sha256', $binary);

        $start = microtime(true);
        $fileId = $repo->guardar($user1, 'cancion-de-prueba.mp3', 'audio/mpeg', 'mp3', $binary);
        $elapsed = microtime(true) - $start;

        $t->assertTrue($fileId > 0, 'El archivo binario se insertó en archivos_musica.');
        echo '  Archivo insertado: ' . strlen($binary) . ' bytes en ' . number_format($elapsed, 3) . " s\n";

        $stmt = $pdo->prepare('SELECT LENGTH(contenido) AS longitud, checksum, tamano_bytes FROM archivos_musica WHERE id = ?');
        $stmt->execute([$fileId]);
        $stored = $stmt->fetch();
        $t->assertSame(1024 * 1024, (int) $stored['longitud'], 'MySQL almacenó los 1 MB completos en LONGBLOB.');
        $t->assertSame($checksum, (string) $stored['checksum'], 'El checksum SHA-256 quedó registrado.');
        $t->assertSame(1024 * 1024, (int) $stored['tamano_bytes'], 'tamano_bytes coincide con el binario.');

        $retrieved = $repo->obtenerContenido($fileId, $user1);
        $t->assertNotNull($retrieved, 'El propietario puede recuperar el archivo.');
        $t->assertSame(1024 * 1024, strlen((string) $retrieved['contenido']), 'El contenido recuperado conserva el tamaño.');
        $t->assertTrue(hash_equals($checksum, hash('sha256', (string) $retrieved['contenido'])), 'El checksum del contenido recuperado coincide.');
        $t->assertTrue($repo->verificarChecksum($fileId, $user1), 'La verificación de checksum del repositorio es correcta.');

        $t->assertTrue($repo->obtenerContenido($fileId, $user2) === null, 'Otro usuario no puede recuperar el archivo a través del repositorio.');

        $metadata = $repo->listarMetadatos($user1);
        $t->assertSame(1, count($metadata), 'La vista de metadatos devuelve el archivo del propietario.');
        $t->assertTrue(!array_key_exists('contenido', $metadata[0] ?? []), 'La consulta de metadatos no incluye el LONGBLOB.');

        $t->assertThrows(function () use ($repo, $user1, $binary): void {
            $repo->guardar($user1, 'duplicado.mp3', 'audio/mpeg', 'mp3', $binary);
        }, 'El checksum bloquea archivos duplicados del mismo usuario.');

        // -----------------------------------------------------------------
        // Canciones: upload, local y youtube
        // -----------------------------------------------------------------
        $insertMusic = $pdo->prepare(
            'INSERT INTO musicas
                (usuario_id, titulo, artista_id, album_id, duracion, genero, fecha_lanzamiento,
                 portada, formato, mime_type, origen, archivo_id, youtube_video_id)
             VALUES
                (:usuario_id, :titulo, :artista_id, :album_id, :duracion, :genero, :fecha,
                 :portada, :formato, :mime_type, :origen, :archivo_id, :youtube_id)'
        );

        $insertMusic->execute([
            ':usuario_id' => $user1,
            ':titulo' => $musicTitle,
            ':artista_id' => $artistId,
            ':album_id' => $albumId,
            ':duracion' => 245,
            ':genero' => 'Rock',
            ':fecha' => '2026-12-09',
            ':portada' => null,
            ':formato' => 'mp3',
            ':mime_type' => 'audio/mpeg',
            ':origen' => 'upload',
            ':archivo_id' => $fileId,
            ':youtube_id' => null,
        ]);
        $music1 = (int) $pdo->lastInsertId();

        $insertMusic->execute([
            ':usuario_id' => $user1,
            ':titulo' => $musicTitle . ' (local)',
            ':artista_id' => $artistId,
            ':album_id' => $albumId,
            ':duracion' => 180,
            ':genero' => 'Rock',
            ':fecha' => '2026-12-09',
            ':portada' => null,
            ':formato' => 'flac',
            ':mime_type' => 'audio/flac',
            ':origen' => 'local',
            ':archivo_id' => null,
            ':youtube_id' => null,
        ]);
        $music2 = (int) $pdo->lastInsertId();

        $insertMusic->execute([
            ':usuario_id' => $user1,
            ':titulo' => $musicTitle . ' (YouTube)',
            ':artista_id' => $artistId,
            ':album_id' => $albumId,
            ':duracion' => 200,
            ':genero' => 'Rock',
            ':fecha' => '2026-12-09',
            ':portada' => null,
            ':formato' => null,
            ':mime_type' => null,
            ':origen' => 'youtube',
            ':archivo_id' => null,
            ':youtube_id' => 'dQw4w9WgXcQ',
        ]);
        $music3 = (int) $pdo->lastInsertId();

        $t->assertTrue($music1 > 0 && $music2 > 0 && $music3 > 0, 'Se crearon canciones con origen upload, local y youtube.');

        // En TiDB Serverless el CHECK no se aplica en runtime (se descarta del
        // DDL), así que se omite: la validación de origen/youtube_video_id la
        // realiza la capa de aplicación antes de escribir.
        if (TestRunner::isTiDB($pdo)) {
            $t->skip('La restricción CHECK de youtube no se aplica en TiDB Serverless (diferencia conocida del motor).');
        } else {
            $t->assertThrows(function () use ($insertMusic, $user1, $artistId, $albumId): void {
                $insertMusic->execute([
                    ':usuario_id' => $user1,
                    ':titulo' => 'YouTube inválido',
                    ':artista_id' => $artistId,
                    ':album_id' => $albumId,
                    ':duracion' => 10,
                    ':genero' => null,
                    ':fecha' => null,
                    ':portada' => null,
                    ':formato' => null,
                    ':mime_type' => null,
                    ':origen' => 'youtube',
                    ':archivo_id' => null,
                    ':youtube_id' => null,
                ]);
            }, 'La restricción CHECK exige youtube_video_id cuando el origen es youtube.');
        }

        $t->assertThrows(function () use ($pdo, $user1, $artistId, $fileId): void {
            $stmt = $pdo->prepare(
                'INSERT INTO musicas (usuario_id, titulo, artista_id, origen, archivo_id)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([$user1, 'Archivo reutilizado', $artistId, 'upload', $fileId]);
        }, 'Un archivo no puede asociarse a dos canciones simultáneamente.');

        // -----------------------------------------------------------------
        // Configuraciones JSON
        // -----------------------------------------------------------------
        $settings = json_encode([
            'tema' => 'dark',
            'color_acento' => '#ff0055',
            'personalizacion' => ['densidad' => 'compacta', 'animaciones' => false],
            'reproduccion' => ['volumen' => 0.8, 'autoplay' => true],
            'biblioteca' => ['orden' => 'artista'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $stmt = $pdo->prepare('INSERT INTO configuraciones_usuario (usuario_id, configuraciones) VALUES (?, ?)');
        $stmt->execute([$user1, $settings]);
        $configId = (int) $pdo->lastInsertId();

        $stmt = $pdo->prepare("SELECT JSON_UNQUOTE(JSON_EXTRACT(configuraciones, '$.tema')) AS tema FROM configuraciones_usuario WHERE usuario_id = ?");
        $stmt->execute([$user1]);
        $t->assertSame('dark', (string) $stmt->fetchColumn(), 'La configuración JSON se almacena y consulta correctamente.');

        $t->assertThrows(function () use ($pdo, $user2): void {
            $stmt = $pdo->prepare('INSERT INTO configuraciones_usuario (usuario_id, configuraciones) VALUES (?, ?)');
            $stmt->execute([$user2, '{"tema": }']);
        }, 'MySQL rechaza un documento JSON inválido.');

        $t->assertThrows(function () use ($stmt, $user1, $settings): void {
            $stmt->execute([$user1, $settings]);
        }, 'Un usuario no puede tener dos filas de configuración.');

        // -----------------------------------------------------------------
        // Playlists y orden
        // -----------------------------------------------------------------
        $stmt = $pdo->prepare('INSERT INTO playlists (usuario_id, nombre, descripcion, es_publica) VALUES (?, ?, ?, ?)');
        $stmt->execute([$user1, $playlistName, 'Playlist temporal de prueba.', 1]);
        $playlist1 = (int) $pdo->lastInsertId();
        $stmt->execute([$user1, $playlistName . ' 2', 'Segunda playlist temporal.', 0]);
        $playlist2 = (int) $pdo->lastInsertId();

        $count = (int) $pdo->query("SELECT COUNT(*) FROM playlists WHERE usuario_id = {$user1}")->fetchColumn();
        $t->assertSame(2, $count, 'Un usuario puede tener múltiples playlists.');

        $insertItem = $pdo->prepare('INSERT INTO playlist_musicas (playlist_id, musica_id, posicion) VALUES (?, ?, ?)');
        $insertItem->execute([$playlist1, $music1, 1]);
        $insertItem->execute([$playlist1, $music2, 2]);
        $insertItem->execute([$playlist2, $music1, 1]);

        $count = (int) $pdo->query("SELECT COUNT(*) FROM playlist_musicas WHERE playlist_id = {$playlist1}")->fetchColumn();
        $t->assertSame(2, $count, 'Una playlist puede relacionar múltiples canciones.');

        $t->assertThrows(function () use ($insertItem, $playlist1, $music1): void {
            $insertItem->execute([$playlist1, $music1, 3]);
        }, 'La misma canción no puede duplicarse dentro de una playlist.');

        $pdo->prepare('UPDATE playlist_musicas SET posicion = 2 WHERE playlist_id = ? AND musica_id = ?')->execute([$playlist1, $music1]);
        $pdo->prepare('UPDATE playlist_musicas SET posicion = 1 WHERE playlist_id = ? AND musica_id = ?')->execute([$playlist1, $music2]);

        $stmt = $pdo->prepare('SELECT musica_id FROM playlist_musicas WHERE playlist_id = ? ORDER BY posicion ASC, id ASC');
        $stmt->execute([$playlist1]);
        $ordered = array_map('intval', array_column($stmt->fetchAll(), 'musica_id'));
        $t->assertSame([$music2, $music1], $ordered, 'El orden de las canciones se puede modificar mediante posicion.');

        // -----------------------------------------------------------------
        // Favoritos e historial
        // -----------------------------------------------------------------
        $stmt = $pdo->prepare('INSERT INTO favoritos (usuario_id, musica_id) VALUES (?, ?)');
        $stmt->execute([$user1, $music1]);
        $favoriteId = (int) $pdo->lastInsertId();

        $t->assertThrows(function () use ($stmt, $user1, $music1): void {
            $stmt->execute([$user1, $music1]);
        }, 'Un usuario no puede guardar dos veces la misma canción como favorita.');

        $insertHistory = $pdo->prepare(
            'INSERT INTO historial_reproduccion
                (usuario_id, musica_id, reproduccion_iniciada, reproduccion_finalizada, segundos_reproducidos)
             VALUES (?, ?, ?, ?, ?)'
        );
        $insertHistory->execute([$user1, $music1, '2026-12-09 10:00:00', '2026-12-09 10:03:00', 180]);
        $history1 = (int) $pdo->lastInsertId();
        $insertHistory->execute([$user1, $music1, '2026-12-09 20:00:00', null, 45]);
        $history2 = (int) $pdo->lastInsertId();

        $count = (int) $pdo->query("SELECT COUNT(*) FROM historial_reproduccion WHERE usuario_id = {$user1} AND musica_id = {$music1}")->fetchColumn();
        $t->assertSame(2, $count, 'La misma canción puede registrarse varias veces en el historial.');

        // -----------------------------------------------------------------
        // Tablas adicionales
        // -----------------------------------------------------------------
        $stmt = $pdo->prepare('INSERT INTO sesiones (id, usuario_id, ip_address, user_agent, datos) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$sessionId, $user1, '127.0.0.1', 'Prueba de integración', '{"csrf":"token-temporal"}']);
        $sessionRow = $stmt->rowCount();

        $stmt = $pdo->prepare('INSERT INTO notificaciones (usuario_id, tipo, titulo, mensaje, datos) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$user1, 'sistema', 'Notificación de prueba ' . $suffix, 'Mensaje temporal.', '{"origen":"test"}']);
        $notificationId = (int) $pdo->lastInsertId();

        $stmt = $pdo->prepare('INSERT INTO cache_api (proveedor, clave_cache, respuesta, expira_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))');
        $stmt->execute(['youtube', $cacheKey, '{"ok":true}']);
        $cacheId = (int) $pdo->lastInsertId();

        $t->assertThrows(function () use ($stmt, $cacheKey): void {
            $stmt->execute(['youtube', $cacheKey, '{"ok":false}']);
        }, 'La caché evita duplicar la misma clave por proveedor.');

        $stmt = $pdo->prepare('INSERT INTO letras (musica_id, fuente, contenido) VALUES (?, ?, ?)');
        $stmt->execute([$music1, 'manual', 'Letra de prueba ' . $suffix]);
        $lyricId = (int) $pdo->lastInsertId();

        $t->assertTrue($sessionRow === 1 && $notificationId > 0 && $cacheId > 0 && $lyricId > 0, 'Las tablas adicionales aceptan registros relacionados.');

        // -----------------------------------------------------------------
        // Reglas de borrado
        // -----------------------------------------------------------------
        $t->assertThrows(function () use ($pdo, $artistId): void {
            $stmt = $pdo->prepare('DELETE FROM artistas WHERE id = ?');
            $stmt->execute([$artistId]);
        }, 'ON DELETE RESTRICT impide borrar un artista que tiene álbumes.');

        $pdo->exec('SAVEPOINT sp_file_delete');
        $pdo->prepare('DELETE FROM archivos_musica WHERE id = ?')->execute([$fileId]);
        $stmt = $pdo->prepare('SELECT archivo_id FROM musicas WHERE id = ?');
        $stmt->execute([$music1]);
        $t->assertSame(null, $stmt->fetchColumn(), 'Al eliminar el archivo, la canción conserva sus metadatos con archivo_id NULL.');

        $pdo->exec('ROLLBACK TO SAVEPOINT sp_file_delete');
        $t->assertNotNull($repo->obtenerContenido($fileId, $user1), 'El ROLLBACK restaura el archivo eliminado en la prueba.');

        $pdo->exec('SAVEPOINT sp_album_delete');
        $pdo->prepare('DELETE FROM albumes WHERE id = ?')->execute([$albumId]);
        $stmt = $pdo->prepare('SELECT album_id FROM musicas WHERE id = ?');
        $stmt->execute([$music1]);
        $t->assertSame(null, $stmt->fetchColumn(), 'Al eliminar el álbum, las canciones permanecen sin álbum.');
        $pdo->exec('ROLLBACK TO SAVEPOINT sp_album_delete');

        $pdo->prepare('DELETE FROM playlists WHERE id = ? AND usuario_id = ?')->execute([$playlist1, $user1]);
        $count = (int) $pdo->query("SELECT COUNT(*) FROM playlist_musicas WHERE playlist_id = {$playlist1}")->fetchColumn();
        $t->assertSame(0, $count, 'Eliminar una playlist borra solo sus relaciones, no las canciones.');
        $count = (int) $pdo->query("SELECT COUNT(*) FROM musicas WHERE id IN ({$music1}, {$music2})")->fetchColumn();
        $t->assertSame(2, $count, 'Las canciones siguen existiendo después de eliminar la playlist.');

        $pdo->exec('SAVEPOINT sp_user_delete');
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$user1]);

        $checks = [
            'usuarios' => $user1,
            'archivos_musica' => $fileId,
            'musicas' => $music1,
            'playlists' => $playlist2,
            'configuraciones_usuario' => $configId,
            'notificaciones' => $notificationId,
            'letras' => $lyricId,
        ];
        foreach ($checks as $table => $id) {
            $count = (int) $pdo->query("SELECT COUNT(*) FROM {$table} WHERE id = {$id}")->fetchColumn();
            $t->assertSame(0, $count, "ON DELETE CASCADE eliminó el registro dependiente en {$table}.");
        }

        $pdo->exec('ROLLBACK TO SAVEPOINT sp_user_delete');
        $t->assertTrue((int) $pdo->query("SELECT COUNT(*) FROM usuarios WHERE id = {$user1}")->fetchColumn() === 1, 'El ROLLBACK restaura el usuario tras la prueba de borrado en cascada.');

        $pdo->rollBack();
        $t->assertTrue(!$pdo->inTransaction(), 'La transacción de prueba se revirtió por completo.');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    // ---------------------------------------------------------------------
    // Limpieza comprobada: no debe quedar ningún dato de prueba.
    // ---------------------------------------------------------------------
    $remaining = [
        'usuarios' => "SELECT COUNT(*) FROM usuarios WHERE username = '{$username}' OR email = '{$email}'",
        'artistas' => "SELECT COUNT(*) FROM artistas WHERE nombre = '{$artistName}'",
        'albumes' => "SELECT COUNT(*) FROM albumes WHERE titulo = '{$albumTitle}'",
        'archivos_musica' => "SELECT COUNT(*) FROM archivos_musica WHERE checksum = '{$checksum}'",
        'musicas' => "SELECT COUNT(*) FROM musicas WHERE titulo = '{$musicTitle}'",
        'playlists' => "SELECT COUNT(*) FROM playlists WHERE nombre = '{$playlistName}'",
        'cache_api' => "SELECT COUNT(*) FROM cache_api WHERE clave_cache = '{$cacheKey}'",
        'sesiones' => "SELECT COUNT(*) FROM sesiones WHERE id = '{$sessionId}'",
    ];

    foreach ($remaining as $table => $sql) {
        $t->assertSame(0, (int) $pdo->query($sql)->fetchColumn(), "No quedaron datos de prueba en {$table}.");
    }

    $t->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM musicas WHERE id = {$music3}")->fetchColumn(), 'La canción de YouTube de prueba también fue revertida.');
};
