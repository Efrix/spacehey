<?php

function moduleFail(string $message): never
{
    setFlash('error', $message);
    redirectTo(moduleReturnLocation());
}

function moduleSuccess(string $message, string $anchor = ''): never
{
    setFlash('success', $message);
    redirectTo(moduleReturnLocation($anchor));
}

function moduleReturnLocation(string $anchor = ''): string
{
    return ($_POST['return_to'] ?? '') === 'feed'
        ? 'index.php#feed'
        : 'index.php?page=modulos' . $anchor;
}

function moduleWrite(string $container, string $query): void
{
    $error = null;
    if (runCql($container, $query, $error) === null) {
        logCqlFailure($error);
        moduleFail('No se pudo guardar el cambio. Revisa Cassandra e inténtalo de nuevo.');
    }
}

function moduleRows(string $container, string $query): array
{
    $error = null;
    $output = runCql($container, $query, $error);
    if ($output === null) {
        logCqlFailure($error);
        $GLOBALS['moduleDataError'] = true;
        return [];
    }

    $rows = parseCqlJsonRows($output);
    foreach ($rows as &$row) {
        foreach (array_keys($row) as $column) {
            if (str_ends_with($column, '_hex')) {
                $decodedColumn = substr($column, 0, -4);
                $row[$decodedColumn] = decodeCqlText($row[$column]);
                unset($row[$column]);
            }
        }
    }
    unset($row);

    return $rows;
}

function moduleRequiredRows(string $container, string $query): array
{
    $error = null;
    $output = runCql($container, $query, $error);
    if ($output === null) {
        logCqlFailure($error);
        moduleFail('No se pudo consultar Cassandra. Inténtalo otra vez.');
    }

    $rows = parseCqlJsonRows($output);
    foreach ($rows as &$row) {
        foreach (array_keys($row) as $column) {
            if (str_ends_with($column, '_hex')) {
                $decodedColumn = substr($column, 0, -4);
                $row[$decodedColumn] = decodeCqlText($row[$column]);
                unset($row[$column]);
            }
        }
    }
    unset($row);

    return $rows;
}

function moduleId(mixed $value): int|false
{
    $id = filter_var($value, FILTER_VALIDATE_INT);
    if ($id === false || $id < 1 || $id > 2147483647) {
        return false;
    }

    return $id;
}

function moduleLookupUser(string $container, string $keyspace, string $username): ?array
{
    $rows = moduleRequiredRows(
        $container,
        sprintf(
            'SELECT JSON usuario_id, textAsBlob(email) AS email_hex FROM %s.usuarios_por_username WHERE username = \'%s\';',
            $keyspace,
            cqlString($username)
        )
    );
    if ($rows === []) {
        return null;
    }

    $account = $rows[0];
    $userId = (int) ($account['usuario_id'] ?? 0);
    $profileRows = moduleRequiredRows(
        $container,
        sprintf(
            'SELECT JSON username, textAsBlob(bio) AS bio_hex, textAsBlob(cancion_perfil) AS cancion_perfil_hex FROM %s.perfiles_por_usuario_id WHERE usuario_id = %d;',
            $keyspace,
            $userId
        )
    );
    $profile = $profileRows[0] ?? [];

    return [
        'id' => $userId,
        'username' => (string) ($profile['username'] ?? $username),
        'email' => (string) ($account['email'] ?? ''),
        'bio' => (string) ($profile['bio'] ?? ''),
        'cancion_perfil' => (string) ($profile['cancion_perfil'] ?? ''),
    ];
}

function moduleInsertNotification(
    string $container,
    string $keyspace,
    int $userId,
    string $type,
    int $referenceId
): void {
    $notificationId = random_int(1, 2000000000);
    moduleWrite(
        $container,
        sprintf(
            "INSERT INTO %s.notificacion_por_usuario (usuario_destino_id, fecha_alerta, notificacion_id, vista, tipo_alerta, referencia_id) VALUES (%d, toTimestamp(now()), %d, false, '%s', %d);",
            $keyspace,
            $userId,
            $notificationId,
            cqlString($type),
            $referenceId
        )
    );
}

function moduleIsBlocked(string $container, string $keyspace, string $username, int $userId): bool
{
    $rows = moduleRequiredRows(
        $container,
        sprintf(
            "SELECT JSON bloqueado_usuario_id FROM %s.bloqueados_por_usuario WHERE username = '%s' LIMIT 100;",
            $keyspace,
            cqlString($username)
        )
    );
    foreach ($rows as $row) {
        if ((int) ($row['bloqueado_usuario_id'] ?? 0) === $userId) {
            return true;
        }
    }

    return false;
}

function moduleIsFriend(string $container, string $keyspace, string $username, int $userId): bool
{
    $rows = moduleRequiredRows(
        $container,
        sprintf(
            "SELECT JSON amigo_id FROM %s.usuarios_amigos_por_username WHERE username = '%s' LIMIT 100;",
            $keyspace,
            cqlString($username)
        )
    );
    foreach ($rows as $row) {
        if ((int) ($row['amigo_id'] ?? 0) === $userId) {
            return true;
        }
    }

    return false;
}

function moduleProcessAction(string $container, string $keyspace, array $user): never
{
    $currentId = (int) $user['id'];
    $currentUsername = (string) $user['username'];
    $moduleAction = (string) ($_POST['module_action'] ?? '');

    if ($moduleAction === 'join_community') {
        $community = trim((string) ($_POST['community'] ?? ''));
        if ($community === '' || strlen($community) > 100) {
            moduleFail('El nombre de la comunidad debe tener entre 1 y 100 caracteres.');
        }
        $existing = moduleRequiredRows(
            $container,
            sprintf('SELECT JSON textAsBlob(comunidad) AS comunidad_hex FROM %s.comunidad_por_usuario WHERE usuario_id = %d LIMIT 50;', $keyspace, $currentId)
        );
        foreach ($existing as $row) {
            if (($row['comunidad'] ?? '') === $community) {
                moduleFail('Ya formas parte de esa comunidad.');
            }
        }
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        moduleWrite(
            $container,
            sprintf(
                "INSERT INTO %s.comunidad_por_usuario (usuario_id, comunidad, fecha_registro, username) VALUES (%d, '%s', '%s', '%s');\nINSERT INTO %s.usuarios_por_comunidad (comunidad, fecha_registro, usuario_id, username, ip_origen) VALUES ('%s', '%s', %d, '%s', '%s');",
                $keyspace,
                $currentId,
                cqlString($community),
                $timestamp,
                cqlString($currentUsername),
                $keyspace,
                cqlString($community),
                $timestamp,
                $currentId,
                cqlString($currentUsername),
                cqlString((string) ($_SERVER['REMOTE_ADDR'] ?? ''))
            )
        );
        moduleSuccess('Te uniste a la comunidad.', '#community');
    }

    if ($moduleAction === 'leave_community') {
        $community = trim((string) ($_POST['community'] ?? ''));
        if ($community === '' || $community === 'SpaceHey') {
            moduleFail('No puedes abandonar la comunidad principal.');
        }
        $rows = moduleRequiredRows(
            $container,
            sprintf('SELECT JSON textAsBlob(comunidad) AS comunidad_hex, fecha_registro FROM %s.comunidad_por_usuario WHERE usuario_id = %d LIMIT 50;', $keyspace, $currentId)
        );
        $membership = null;
        foreach ($rows as $row) {
            if (($row['comunidad'] ?? '') === $community) {
                $membership = $row;
                break;
            }
        }
        if ($membership === null) {
            moduleFail('No formas parte de esa comunidad.');
        }
        $timestamp = cqlString((string) ($membership['fecha_registro'] ?? ''));
        moduleWrite(
            $container,
            sprintf(
                "DELETE FROM %s.comunidad_por_usuario WHERE usuario_id = %d AND comunidad = '%s' AND fecha_registro = '%s';\nDELETE FROM %s.usuarios_por_comunidad WHERE comunidad = '%s' AND fecha_registro = '%s' AND usuario_id = %d;",
                $keyspace,
                $currentId,
                cqlString($community),
                $timestamp,
                $keyspace,
                cqlString($community),
                $timestamp,
                $currentId
            )
        );
        moduleSuccess('Abandonaste la comunidad.', '#community');
    }

    if ($moduleAction === 'send_friend_request') {
        $targetUsername = strtolower(trim((string) ($_POST['target_username'] ?? '')));
        if (preg_match('/^[a-z0-9._-]{3,24}$/', $targetUsername) !== 1) {
            moduleFail('Escribe un nombre de usuario válido.');
        }
        $target = moduleLookupUser($container, $keyspace, $targetUsername);
        if ($target === null || (int) $target['id'] === $currentId) {
            moduleFail('No encontramos a esa persona.');
        }
        if (
            moduleIsBlocked($container, $keyspace, $currentUsername, (int) $target['id'])
            || moduleIsBlocked($container, $keyspace, (string) $target['username'], $currentId)
        ) {
            moduleFail('No se pueden enviar solicitudes entre cuentas con un bloqueo activo.');
        }
        if (moduleIsFriend($container, $keyspace, $currentUsername, (int) $target['id'])) {
            moduleFail('Ya son amigos.');
        }
        $outgoing = moduleRequiredRows(
            $container,
            sprintf(
                'SELECT JSON solicitud_id, textAsBlob(estatus) AS estatus_hex, receptor_id FROM %s.solicitudes_por_emisor WHERE emisor_id = %d LIMIT 100;',
                $keyspace,
                $currentId
            )
        );
        foreach ($outgoing as $request) {
            if (
                (int) ($request['receptor_id'] ?? 0) === (int) $target['id']
                && strtoupper((string) ($request['estatus'] ?? '')) === 'PENDIENTE'
            ) {
                moduleFail('Ya hay una solicitud pendiente para esa persona.');
            }
        }
        $requestId = random_int(1, 2000000000);
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        moduleWrite(
            $container,
            sprintf(
                "INSERT INTO %s.solicitudes_por_emisor (emisor_id, fecha_envio, solicitud_id, estatus, receptor_id, receptor_username) VALUES (%d, '%s', %d, 'PENDIENTE', %d, '%s');\nINSERT INTO %s.solicitudes_por_receptor (receptor_id, fecha_envio, solicitud_id, estatus, emisor_username) VALUES (%d, '%s', %d, 'PENDIENTE', '%s');",
                $keyspace,
                $currentId,
                $timestamp,
                $requestId,
                (int) $target['id'],
                cqlString((string) $target['username']),
                $keyspace,
                (int) $target['id'],
                $timestamp,
                $requestId,
                cqlString($currentUsername)
            )
        );
        moduleInsertNotification($container, $keyspace, (int) $target['id'], 'solicitud_amistad', $requestId);
        moduleSuccess('Solicitud de amistad enviada.', '#relations');
    }

    if ($moduleAction === 'respond_friend_request') {
        $requestId = moduleId($_POST['request_id'] ?? null);
        $decision = (string) ($_POST['decision'] ?? '');
        if ($requestId === false || $requestId === null || !in_array($decision, ['accept', 'reject'], true)) {
            moduleFail('La solicitud o la respuesta no son válidas.');
        }
        $requests = moduleRequiredRows(
            $container,
            sprintf(
                'SELECT JSON fecha_envio, solicitud_id, textAsBlob(estatus) AS estatus_hex, textAsBlob(emisor_username) AS emisor_username_hex FROM %s.solicitudes_por_receptor WHERE receptor_id = %d LIMIT 100;',
                $keyspace,
                $currentId
            )
        );
        $request = null;
        foreach ($requests as $candidate) {
            if ((int) ($candidate['solicitud_id'] ?? 0) === $requestId) {
                $request = $candidate;
                break;
            }
        }
        if ($request === null || strtoupper((string) ($request['estatus'] ?? '')) !== 'PENDIENTE') {
            moduleFail('La solicitud ya no existe o fue atendida.');
        }
        $sender = moduleLookupUser($container, $keyspace, (string) ($request['emisor_username'] ?? ''));
        if ($sender === null) {
            moduleFail('No encontramos la cuenta que envió la solicitud.');
        }
        if (
            moduleIsBlocked($container, $keyspace, $currentUsername, (int) $sender['id'])
            || moduleIsBlocked($container, $keyspace, (string) $sender['username'], $currentId)
        ) {
            moduleFail('Desbloquea a esta persona antes de aceptar su solicitud.');
        }
        $status = $decision === 'accept' ? 'ACEPTADA' : 'RECHAZADA';
        $timestamp = cqlString((string) ($request['fecha_envio'] ?? ''));
        $statements = [
            sprintf(
                "UPDATE %s.solicitudes_por_receptor SET estatus = '%s' WHERE receptor_id = %d AND fecha_envio = '%s' AND solicitud_id = %d;",
                $keyspace,
                $status,
                $currentId,
                $timestamp,
                $requestId
            ),
            sprintf(
                "UPDATE %s.solicitudes_por_emisor SET estatus = '%s' WHERE emisor_id = %d AND fecha_envio = '%s' AND solicitud_id = %d;",
                $keyspace,
                $status,
                (int) $sender['id'],
                $timestamp,
                $requestId
            ),
        ];
        if ($decision === 'accept') {
            $statements[] = sprintf(
                "INSERT INTO %s.usuarios_amigos_por_username (username, amigo_id, amigo_username, email, comunidad, bio, cancion_perfil) VALUES ('%s', %d, '%s', '%s', 'SpaceHey', '%s', '%s');",
                $keyspace,
                cqlString($currentUsername),
                (int) $sender['id'],
                cqlString((string) $sender['username']),
                cqlString((string) $sender['email']),
                cqlString((string) $sender['bio']),
                cqlString((string) $sender['cancion_perfil'])
            );
            $statements[] = sprintf(
                "INSERT INTO %s.usuarios_amigos_por_username (username, amigo_id, amigo_username, email, comunidad, bio, cancion_perfil) VALUES ('%s', %d, '%s', '%s', 'SpaceHey', '%s', '%s');",
                $keyspace,
                cqlString((string) $sender['username']),
                $currentId,
                cqlString($currentUsername),
                cqlString((string) $user['email']),
                cqlString((string) $user['bio']),
                ''
            );
        }
        moduleWrite($container, implode("\n", $statements));
        if ($decision === 'accept') {
            moduleInsertNotification($container, $keyspace, (int) $sender['id'], 'amistad_aceptada', $requestId);
        }
        moduleSuccess($decision === 'accept' ? 'Ahora son amigos.' : 'Solicitud rechazada.', '#relations');
    }

    if ($moduleAction === 'block_user') {
        $targetUsername = strtolower(trim((string) ($_POST['target_username'] ?? '')));
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if (preg_match('/^[a-z0-9._-]{3,24}$/', $targetUsername) !== 1 || strlen($reason) > 200) {
            moduleFail('Revisa el usuario y el motivo del bloqueo (máximo 200 caracteres).');
        }
        $target = moduleLookupUser($container, $keyspace, $targetUsername);
        if ($target === null || (int) $target['id'] === $currentId) {
            moduleFail('No encontramos a esa persona.');
        }
        $statements = [
            sprintf(
                "INSERT INTO %s.bloqueados_por_usuario (username, bloqueado_usuario_id, fecha_bloqueo, motivo) VALUES ('%s', %d, toTimestamp(now()), '%s');",
                $keyspace,
                cqlString($currentUsername),
                (int) $target['id'],
                cqlString($reason)
            ),
            sprintf("DELETE FROM %s.usuarios_amigos_por_username WHERE username = '%s' AND amigo_id = %d;", $keyspace, cqlString($currentUsername), (int) $target['id']),
            sprintf("DELETE FROM %s.usuarios_amigos_por_username WHERE username = '%s' AND amigo_id = %d;", $keyspace, cqlString((string) $target['username']), $currentId),
        ];
        for ($position = 1; $position <= 10; $position++) {
            $statements[] = sprintf(
                "DELETE FROM %s.top_amigos_por_usuario WHERE username = '%s' AND posicion = %d AND amigo_id = %d;",
                $keyspace,
                cqlString($currentUsername),
                $position,
                (int) $target['id']
            );
            $statements[] = sprintf(
                "DELETE FROM %s.top_amigos_por_usuario WHERE username = '%s' AND posicion = %d AND amigo_id = %d;",
                $keyspace,
                cqlString((string) $target['username']),
                $position,
                $currentId
            );
        }
        moduleWrite($container, implode("\n", $statements));
        moduleSuccess('La cuenta quedó bloqueada y se retiró de tus amistades.', '#relations');
    }

    if ($moduleAction === 'unblock_user') {
        $targetId = moduleId($_POST['target_id'] ?? null);
        if ($targetId === false) {
            moduleFail('La cuenta seleccionada no es válida.');
        }
        moduleWrite(
            $container,
            sprintf(
                "DELETE FROM %s.bloqueados_por_usuario WHERE username = '%s' AND bloqueado_usuario_id = %d;",
                $keyspace,
                cqlString($currentUsername),
                $targetId
            )
        );
        moduleSuccess('Cuenta desbloqueada.', '#relations');
    }

    if ($moduleAction === 'set_top_friend') {
        $friendId = moduleId($_POST['friend_id'] ?? null);
        $position = filter_var($_POST['position'] ?? null, FILTER_VALIDATE_INT);
        if ($friendId === false || $position === false || $position < 1 || $position > 10) {
            moduleFail('Elige una amistad y una posición entre 1 y 10.');
        }
        if (!moduleIsFriend($container, $keyspace, $currentUsername, $friendId)) {
            moduleFail('Solo puedes destacar a alguien que ya es tu amigo.');
        }
        $friends = moduleRequiredRows(
            $container,
            sprintf(
                "SELECT JSON amigo_id, textAsBlob(amigo_username) AS amigo_username_hex FROM %s.usuarios_amigos_por_username WHERE username = '%s' LIMIT 100;",
                $keyspace,
                cqlString($currentUsername)
            )
        );
        $friend = null;
        foreach ($friends as $candidate) {
            if ((int) ($candidate['amigo_id'] ?? 0) === $friendId) {
                $friend = $candidate;
                break;
            }
        }
        if ($friend === null) {
            moduleFail('No encontramos esa amistad.');
        }
        $statements = [];
        for ($oldPosition = 1; $oldPosition <= 10; $oldPosition++) {
            $statements[] = sprintf(
                "DELETE FROM %s.top_amigos_por_usuario WHERE username = '%s' AND posicion = %d AND amigo_id = %d;",
                $keyspace,
                cqlString($currentUsername),
                $oldPosition,
                $friendId
            );
        }
        $statements[] = sprintf(
            "INSERT INTO %s.top_amigos_por_usuario (username, posicion, amigo_id, amigo_username) VALUES ('%s', %d, %d, '%s');",
            $keyspace,
            cqlString($currentUsername),
            $position,
            $friendId,
            cqlString((string) $friend['amigo_username'])
        );
        moduleWrite($container, implode("\n", $statements));
        moduleSuccess('Tu lista de mejores amigos quedó actualizada.', '#relations');
    }

    if ($moduleAction === 'react_post') {
        $postId = moduleId($_POST['post_id'] ?? null);
        $reaction = (string) ($_POST['reaction'] ?? '');
        $allowedReactions = ['Me gusta', 'Me encanta', 'Apoyo'];
        if ($postId === false || !in_array($reaction, $allowedReactions, true)) {
            moduleFail('La publicación o la reacción no son válidas.');
        }
        $posts = moduleRequiredRows(
            $container,
            sprintf(
                'SELECT JSON usuario_id, textAsBlob(username) AS username_hex, textAsBlob(visibilidad) AS visibilidad_hex FROM %s.posts_por_id WHERE post_id = %d;',
                $keyspace,
                $postId
            )
        );
        $post = $posts[0] ?? null;
        if ($post === null) {
            moduleFail('No encontramos esa publicación.');
        }
        $ownerId = (int) ($post['usuario_id'] ?? 0);
        if (($post['visibilidad'] ?? '') === 'privada' && $ownerId !== $currentId) {
            moduleFail('No puedes reaccionar a una publicación privada.');
        }
        $icon = match ($reaction) {
            'Me encanta' => 'heart',
            'Apoyo' => 'support',
            default => 'like',
        };
        $postReactions = moduleRequiredRows(
            $container,
            sprintf(
                'SELECT JSON fecha_reaccion, reaccion_id, usuario_id, textAsBlob(nombre_reaccion) AS nombre_reaccion_hex FROM %s.reacciones_por_post WHERE post_id = %d LIMIT 100;',
                $keyspace,
                $postId
            )
        );
        $existingReaction = null;
        foreach ($postReactions as $postReaction) {
            if ((int) ($postReaction['usuario_id'] ?? 0) === $currentId) {
                $existingReaction = $postReaction;
                break;
            }
        }
        if ($existingReaction !== null && ($existingReaction['nombre_reaccion'] ?? '') === $reaction) {
            moduleWrite(
                $container,
                sprintf(
                    "DELETE FROM %s.reacciones_por_post WHERE post_id = %d AND fecha_reaccion = '%s' AND reaccion_id = %d;\nDELETE FROM %s.reacciones_por_usuario WHERE usuario_id = %d AND fecha_reaccion = '%s' AND reaccion_id = %d;",
                    $keyspace,
                    $postId,
                    cqlString((string) $existingReaction['fecha_reaccion']),
                    (int) $existingReaction['reaccion_id'],
                    $keyspace,
                    $currentId,
                    cqlString((string) $existingReaction['fecha_reaccion']),
                    (int) $existingReaction['reaccion_id']
                )
            );
            moduleSuccess('Quitaste tu reacción.', '#content');
        }
        if ($existingReaction !== null) {
            moduleWrite(
                $container,
                sprintf(
                    "UPDATE %s.reacciones_por_post SET nombre_reaccion = '%s', icono_url = '%s' WHERE post_id = %d AND fecha_reaccion = '%s' AND reaccion_id = %d;\nUPDATE %s.reacciones_por_usuario SET nombre_reaccion = '%s' WHERE usuario_id = %d AND fecha_reaccion = '%s' AND reaccion_id = %d;",
                    $keyspace,
                    cqlString($reaction),
                    cqlString($icon),
                    $postId,
                    cqlString((string) $existingReaction['fecha_reaccion']),
                    (int) $existingReaction['reaccion_id'],
                    $keyspace,
                    cqlString($reaction),
                    $currentId,
                    cqlString((string) $existingReaction['fecha_reaccion']),
                    (int) $existingReaction['reaccion_id']
                )
            );
        } else {
            $reactionId = random_int(1, 2000000000);
            $timestamp = gmdate('Y-m-d\TH:i:s\Z');
            moduleWrite(
                $container,
                sprintf(
                    "INSERT INTO %s.reacciones_por_post (post_id, fecha_reaccion, reaccion_id, usuario_id, username, nombre_reaccion, icono_url) VALUES (%d, '%s', %d, %d, '%s', '%s', '%s');\nINSERT INTO %s.reacciones_por_usuario (usuario_id, fecha_reaccion, reaccion_id, nombre_reaccion, autor_post_username) VALUES (%d, '%s', %d, '%s', '%s');",
                    $keyspace,
                    $postId,
                    $timestamp,
                    $reactionId,
                    $currentId,
                    cqlString($currentUsername),
                    cqlString($reaction),
                    cqlString($icon),
                    $keyspace,
                    $currentId,
                    $timestamp,
                    $reactionId,
                    cqlString($reaction),
                    cqlString((string) $post['username'])
                )
            );
        }
        if ($ownerId !== $currentId) {
            moduleInsertNotification($container, $keyspace, $ownerId, 'reaccion', $postId);
        }
        moduleSuccess($existingReaction === null ? 'Reacción agregada.' : 'Actualizaste tu reacción.', '#content');
    }

    if ($moduleAction === 'tag_post') {
        $postId = moduleId($_POST['post_id'] ?? null);
        $targetUsername = strtolower(trim((string) ($_POST['target_username'] ?? '')));
        if ($postId === false || preg_match('/^[a-z0-9._-]{3,24}$/', $targetUsername) !== 1) {
            moduleFail('Indica una publicación y una cuenta válidas.');
        }
        $postRows = moduleRequiredRows(
            $container,
            sprintf(
                'SELECT JSON usuario_id, fecha_publicacion, textAsBlob(username) AS username_hex, textAsBlob(contenido) AS contenido_hex, textAsBlob(visibilidad) AS visibilidad_hex FROM %s.posts_por_id WHERE post_id = %d;',
                $keyspace,
                $postId
            )
        );
        $post = $postRows[0] ?? null;
        if ($post === null || (int) ($post['usuario_id'] ?? 0) !== $currentId || ($post['visibilidad'] ?? '') !== 'publica') {
            moduleFail('Solo puedes etiquetar en tus publicaciones públicas.');
        }
        $target = moduleLookupUser($container, $keyspace, $targetUsername);
        if ($target === null || (int) $target['id'] === $currentId) {
            moduleFail('No encontramos a esa persona.');
        }
        $timestamp = cqlString((string) ($post['fecha_publicacion'] ?? ''));
        moduleWrite(
            $container,
            sprintf(
                "INSERT INTO %s.etiquetado_por_publicacion (post_id, usuario_etiquetado_id, username_etiquetado) VALUES (%d, %d, '%s');\nINSERT INTO %s.publicaciones_por_etiquetado (usuario_etiquetado_id, fecha_publicacion, post_id, autor_id, autor_username, contenido) VALUES (%d, '%s', %d, %d, '%s', '%s');",
                $keyspace,
                $postId,
                (int) $target['id'],
                cqlString((string) $target['username']),
                $keyspace,
                (int) $target['id'],
                $timestamp,
                $postId,
                $currentId,
                cqlString((string) $post['username']),
                cqlString((string) $post['contenido'])
            )
        );
        moduleInsertNotification($container, $keyspace, (int) $target['id'], 'etiqueta', $postId);
        moduleSuccess('La persona quedó etiquetada en tu publicación.', '#content');
    }

    if ($moduleAction === 'create_album') {
        $title = trim((string) ($_POST['title'] ?? ''));
        if ($title === '' || strlen($title) > 100) {
            moduleFail('El título del álbum debe tener entre 1 y 100 caracteres.');
        }
        $albumId = random_int(1, 2000000000);
        $date = gmdate('Y-m-d');
        moduleWrite(
            $container,
            sprintf(
                "INSERT INTO %s.albumes_por_usuario (usuario_id, fecha_creacion, album_id, titulo) VALUES (%d, '%s', %d, '%s');",
                $keyspace,
                $currentId,
                $date,
                $albumId,
                cqlString($title)
            )
        );
        moduleSuccess('Álbum creado.', '#content');
    }

    if ($moduleAction === 'upload_photo') {
        $albumId = moduleId($_POST['album_id'] ?? null);
        if ($albumId === false) {
            moduleFail('Selecciona un álbum válido.');
        }
        $albums = moduleRequiredRows(
            $container,
            sprintf(
                'SELECT JSON album_id FROM %s.albumes_por_usuario WHERE usuario_id = %d LIMIT 50;',
                $keyspace,
                $currentId
            )
        );
        $ownsAlbum = false;
        foreach ($albums as $album) {
            if ((int) ($album['album_id'] ?? 0) === $albumId) {
                $ownsAlbum = true;
                break;
            }
        }
        if (!$ownsAlbum) {
            moduleFail('Ese álbum no existe o no te pertenece.');
        }
        $upload = $_FILES['photo'] ?? null;
        if (!is_array($upload) || (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            moduleFail('Selecciona una imagen válida para subir.');
        }
        if ((int) ($upload['size'] ?? 0) > 5 * 1024 * 1024) {
            moduleFail('La imagen no puede superar 5 MB.');
        }
        $temporaryPath = (string) ($upload['tmp_name'] ?? '');
        if (!is_uploaded_file($temporaryPath)) {
            moduleFail('No se pudo validar el archivo recibido.');
        }
        $fileInfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $fileInfo->file($temporaryPath);
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!is_string($mimeType) || !isset($extensions[$mimeType]) || @getimagesize($temporaryPath) === false) {
            moduleFail('Solo se aceptan imágenes JPEG, PNG o WebP.');
        }

        $relativeDirectory = 'uploads/' . $currentId . '/' . $albumId;
        $absoluteDirectory = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeDirectory);
        if (!is_dir($absoluteDirectory) && !mkdir($absoluteDirectory, 0750, true) && !is_dir($absoluteDirectory)) {
            moduleFail('No se pudo preparar el almacenamiento de imágenes.');
        }
        $filename = bin2hex(random_bytes(12)) . '.' . $extensions[$mimeType];
        $absolutePath = $absoluteDirectory . DIRECTORY_SEPARATOR . $filename;
        if (!move_uploaded_file($temporaryPath, $absolutePath)) {
            moduleFail('No se pudo guardar la imagen en el servidor.');
        }
        $photoId = random_int(1, 2000000000);
        $relativePath = $relativeDirectory . '/' . $filename;
        $error = null;
        $query = sprintf(
            "INSERT INTO %s.fotos_por_album (album_id, foto_id, ruta_archivo, descripcion) VALUES (%d, %d, '%s', '%s');",
            $keyspace,
            $albumId,
            $photoId,
            cqlString($relativePath),
            cqlString(substr(trim((string) ($_POST['description'] ?? '')), 0, 200))
        );
        if (runCql($container, $query, $error) === null) {
            unlink($absolutePath);
            logCqlFailure($error);
            moduleFail('La imagen se subió, pero no se pudo registrar en el álbum.');
        }
        moduleSuccess('Imagen añadida al álbum.', '#content');
    }

    if ($moduleAction === 'start_conversation') {
        $targetUsername = strtolower(trim((string) ($_POST['target_username'] ?? '')));
        $message = trim((string) ($_POST['message'] ?? ''));
        if (preg_match('/^[a-z0-9._-]{3,24}$/', $targetUsername) !== 1 || $message === '' || strlen($message) > 2000) {
            moduleFail('Indica una cuenta y un mensaje de hasta 2000 caracteres.');
        }
        $target = moduleLookupUser($container, $keyspace, $targetUsername);
        if ($target === null || (int) $target['id'] === $currentId) {
            moduleFail('No encontramos a esa persona.');
        }
        if (
            moduleIsBlocked($container, $keyspace, $currentUsername, (int) $target['id'])
            || moduleIsBlocked($container, $keyspace, (string) $target['username'], $currentId)
        ) {
            moduleFail('No se pueden enviar mensajes entre cuentas con un bloqueo activo.');
        }
        $conversationId = random_int(1, 2000000000);
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        $messageId = random_int(1, 2000000000);
        moduleWrite(
            $container,
            sprintf(
                "INSERT INTO %s.conversaciones_por_usuario (usuario_id, fecha_creacion, conversacion_id, tipo, rol_chat) VALUES (%d, '%s', %d, 'directa', 'participante');\nINSERT INTO %s.conversaciones_por_usuario (usuario_id, fecha_creacion, conversacion_id, tipo, rol_chat) VALUES (%d, '%s', %d, 'directa', 'participante');\nINSERT INTO %s.participantes_por_conversacion (conversacion_id, usuario_id, username, rol_chat) VALUES (%d, %d, '%s', 'participante');\nINSERT INTO %s.participantes_por_conversacion (conversacion_id, usuario_id, username, rol_chat) VALUES (%d, %d, '%s', 'participante');\nINSERT INTO %s.mensajes_por_conversacion (conversacion_id, fecha_envio, mensaje_id, emisor_id, emisor_username, contenido, leido) VALUES (%d, '%s', %d, %d, '%s', '%s', false);",
                $keyspace,
                $currentId,
                $timestamp,
                $conversationId,
                $keyspace,
                (int) $target['id'],
                $timestamp,
                $conversationId,
                $keyspace,
                $conversationId,
                $currentId,
                cqlString($currentUsername),
                $keyspace,
                $conversationId,
                (int) $target['id'],
                cqlString((string) $target['username']),
                $keyspace,
                $conversationId,
                $timestamp,
                $messageId,
                $currentId,
                cqlString($currentUsername),
                cqlString($message)
            )
        );
        moduleInsertNotification($container, $keyspace, (int) $target['id'], 'mensaje', $conversationId);
        moduleSuccess('Conversación iniciada y mensaje enviado.', '#messages');
    }

    if ($moduleAction === 'send_message') {
        $conversationId = moduleId($_POST['conversation_id'] ?? null);
        $message = trim((string) ($_POST['message'] ?? ''));
        if ($conversationId === false || $message === '' || strlen($message) > 2000) {
            moduleFail('Escribe un mensaje de hasta 2000 caracteres en una conversación válida.');
        }
        $participants = moduleRequiredRows(
            $container,
            sprintf(
                'SELECT JSON usuario_id, textAsBlob(username) AS username_hex FROM %s.participantes_por_conversacion WHERE conversacion_id = %d LIMIT 50;',
                $keyspace,
                $conversationId
            )
        );
        $recipients = [];
        $isParticipant = false;
        foreach ($participants as $participant) {
            $participantId = (int) ($participant['usuario_id'] ?? 0);
            if ($participantId === $currentId) {
                $isParticipant = true;
            } else {
                $recipients[] = [
                    'id' => $participantId,
                    'username' => (string) ($participant['username'] ?? ''),
                ];
            }
        }
        if (!$isParticipant) {
            moduleFail('No tienes acceso a esa conversación.');
        }
        foreach ($recipients as $recipient) {
            if (
                moduleIsBlocked($container, $keyspace, $currentUsername, (int) $recipient['id'])
                || moduleIsBlocked($container, $keyspace, (string) $recipient['username'], $currentId)
            ) {
                moduleFail('No se pueden enviar mensajes entre cuentas con un bloqueo activo.');
            }
        }
        $messageId = random_int(1, 2000000000);
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        moduleWrite(
            $container,
            sprintf(
                "INSERT INTO %s.mensajes_por_conversacion (conversacion_id, fecha_envio, mensaje_id, emisor_id, emisor_username, contenido, leido) VALUES (%d, '%s', %d, %d, '%s', '%s', false);",
                $keyspace,
                $conversationId,
                $timestamp,
                $messageId,
                $currentId,
                cqlString($currentUsername),
                cqlString($message)
            )
        );
        foreach ($recipients as $recipient) {
            moduleInsertNotification($container, $keyspace, (int) $recipient['id'], 'mensaje', $conversationId);
        }
        moduleSuccess('Mensaje enviado.', '#messages');
    }

    if ($moduleAction === 'mark_conversation_read') {
        $conversationId = moduleId($_POST['conversation_id'] ?? null);
        if ($conversationId === false) {
            moduleFail('La conversación seleccionada no es válida.');
        }
        $participants = moduleRequiredRows(
            $container,
            sprintf('SELECT JSON usuario_id FROM %s.participantes_por_conversacion WHERE conversacion_id = %d LIMIT 50;', $keyspace, $conversationId)
        );
        $isParticipant = false;
        foreach ($participants as $participant) {
            if ((int) ($participant['usuario_id'] ?? 0) === $currentId) {
                $isParticipant = true;
            }
        }
        if (!$isParticipant) {
            moduleFail('No tienes acceso a esa conversación.');
        }
        $messages = moduleRequiredRows(
            $container,
            sprintf(
                'SELECT JSON fecha_envio, mensaje_id, emisor_id, leido FROM %s.mensajes_por_conversacion WHERE conversacion_id = %d LIMIT 100;',
                $keyspace,
                $conversationId
            )
        );
        $updates = [];
        foreach ($messages as $messageRow) {
            if ((int) ($messageRow['emisor_id'] ?? 0) !== $currentId && ($messageRow['leido'] ?? false) !== true) {
                $updates[] = sprintf(
                    "UPDATE %s.mensajes_por_conversacion SET leido = true WHERE conversacion_id = %d AND fecha_envio = '%s' AND mensaje_id = %d;",
                    $keyspace,
                    $conversationId,
                    cqlString((string) ($messageRow['fecha_envio'] ?? '')),
                    (int) ($messageRow['mensaje_id'] ?? 0)
                );
            }
        }
        if ($updates !== []) {
            moduleWrite($container, implode("\n", $updates));
        }
        moduleSuccess('Mensajes marcados como leídos.', '#messages');
    }

    if ($moduleAction === 'mark_notification_read') {
        $notificationId = moduleId($_POST['notification_id'] ?? null);
        if ($notificationId === false) {
            moduleFail('La notificación seleccionada no es válida.');
        }
        $notifications = moduleRequiredRows(
            $container,
            sprintf(
                'SELECT JSON fecha_alerta, notificacion_id FROM %s.notificacion_por_usuario WHERE usuario_destino_id = %d LIMIT 100;',
                $keyspace,
                $currentId
            )
        );
        $notification = null;
        foreach ($notifications as $candidate) {
            if ((int) ($candidate['notificacion_id'] ?? 0) === $notificationId) {
                $notification = $candidate;
                break;
            }
        }
        if ($notification === null) {
            moduleFail('No encontramos esa notificación.');
        }
        moduleWrite(
            $container,
            sprintf(
                'UPDATE %s.notificacion_por_usuario SET vista = true WHERE usuario_destino_id = %d AND fecha_alerta = \'%s\' AND notificacion_id = %d;',
                $keyspace,
                $currentId,
                cqlString((string) $notification['fecha_alerta']),
                $notificationId
            )
        );
        moduleSuccess('Notificación marcada como leída.', '#notifications');
    }

    if ($moduleAction === 'create_group') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $category = trim((string) ($_POST['category'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        if ($name === '' || strlen($name) > 100 || $category === '' || strlen($category) > 60 || strlen($description) > 500) {
            moduleFail('El grupo requiere nombre y categoría (máximo 100 y 60 caracteres); la descripción permite 500.');
        }
        $groupId = random_int(1, 2000000000);
        $joinedAt = gmdate('Y-m-d');
        moduleWrite(
            $container,
            sprintf(
                "INSERT INTO %s.grupos_por_categoria (categoria, grupo_id, nombre, descripcion) VALUES ('%s', %d, '%s', '%s');\nINSERT INTO %s.grupos_por_usuario (usuario_id, grupo_id, nombre_grupo, categoria, rol_miembro, fecha_union) VALUES (%d, %d, '%s', '%s', 'administrador', '%s');\nINSERT INTO %s.miembros_por_grupo (grupo_id, usuario_id, rol_miembro, username, fecha_union) VALUES (%d, %d, 'administrador', '%s', '%s');",
                $keyspace,
                cqlString($category),
                $groupId,
                cqlString($name),
                cqlString($description),
                $keyspace,
                $currentId,
                $groupId,
                cqlString($name),
                cqlString($category),
                $joinedAt,
                $keyspace,
                $groupId,
                $currentId,
                cqlString($currentUsername),
                $joinedAt
            )
        );
        moduleSuccess('Grupo creado; ya eres su administrador.', '#groups');
    }

    if ($moduleAction === 'join_group') {
        $groupId = moduleId($_POST['group_id'] ?? null);
        $category = trim((string) ($_POST['category'] ?? ''));
        if ($groupId === false || $category === '' || strlen($category) > 60) {
            moduleFail('El grupo o la categoría no son válidos.');
        }
        $groups = moduleRequiredRows(
            $container,
            sprintf(
                "SELECT JSON grupo_id, textAsBlob(nombre) AS nombre_hex, textAsBlob(descripcion) AS descripcion_hex FROM %s.grupos_por_categoria WHERE categoria = '%s' LIMIT 100;",
                $keyspace,
                cqlString($category)
            )
        );
        $group = null;
        foreach ($groups as $candidate) {
            if ((int) ($candidate['grupo_id'] ?? 0) === $groupId) {
                $group = $candidate;
                break;
            }
        }
        if ($group === null) {
            moduleFail('No encontramos ese grupo en la categoría seleccionada.');
        }
        $joined = moduleRequiredRows(
            $container,
            sprintf('SELECT JSON grupo_id FROM %s.grupos_por_usuario WHERE usuario_id = %d LIMIT 100;', $keyspace, $currentId)
        );
        foreach ($joined as $row) {
            if ((int) ($row['grupo_id'] ?? 0) === $groupId) {
                moduleFail('Ya formas parte de ese grupo.');
            }
        }
        $date = gmdate('Y-m-d');
        moduleWrite(
            $container,
            sprintf(
                "INSERT INTO %s.grupos_por_usuario (usuario_id, grupo_id, nombre_grupo, categoria, rol_miembro, fecha_union) VALUES (%d, %d, '%s', '%s', 'miembro', '%s');\nINSERT INTO %s.miembros_por_grupo (grupo_id, usuario_id, rol_miembro, username, fecha_union) VALUES (%d, %d, 'miembro', '%s', '%s');",
                $keyspace,
                $currentId,
                $groupId,
                cqlString((string) $group['nombre']),
                cqlString($category),
                $date,
                $keyspace,
                $groupId,
                $currentId,
                cqlString($currentUsername),
                $date
            )
        );
        moduleSuccess('Te uniste al grupo.', '#groups');
    }

    if ($moduleAction === 'leave_group') {
        $groupId = moduleId($_POST['group_id'] ?? null);
        if ($groupId === false) {
            moduleFail('El grupo seleccionado no es válido.');
        }
        $myGroups = moduleRequiredRows(
            $container,
            sprintf(
                'SELECT JSON grupo_id, textAsBlob(rol_miembro) AS rol_miembro_hex FROM %s.grupos_por_usuario WHERE usuario_id = %d LIMIT 100;',
                $keyspace,
                $currentId
            )
        );
        $membership = null;
        foreach ($myGroups as $candidate) {
            if ((int) ($candidate['grupo_id'] ?? 0) === $groupId) {
                $membership = $candidate;
                break;
            }
        }
        if ($membership === null) {
            moduleFail('No formas parte de ese grupo.');
        }
        if (($membership['rol_miembro'] ?? '') === 'administrador') {
            moduleFail('El administrador no puede abandonar su grupo. Asigna otro administrador antes.');
        }
        $events = moduleRequiredRows(
            $container,
            sprintf(
                'SELECT JSON fecha_evento, evento_id FROM %s.eventos_por_grupo WHERE grupo_id = %d LIMIT 100;',
                $keyspace,
                $groupId
            )
        );
        $statements = [];
        foreach ($events as $event) {
            $eventId = (int) ($event['evento_id'] ?? 0);
            $eventDate = cqlString((string) ($event['fecha_evento'] ?? ''));
            $statements[] = sprintf(
                'DELETE FROM %s.asistentes_por_evento WHERE evento_id = %d AND usuario_id = %d;',
                $keyspace,
                $eventId,
                $currentId
            );
            $statements[] = sprintf(
                "DELETE FROM %s.eventos_por_usuario WHERE usuario_id = %d AND fecha_evento = '%s' AND evento_id = %d;",
                $keyspace,
                $currentId,
                $eventDate,
                $eventId
            );
        }
        $statements[] = sprintf(
            'DELETE FROM %s.miembros_por_grupo WHERE grupo_id = %d AND usuario_id = %d;',
            $keyspace,
            $groupId,
            $currentId
        );
        $statements[] = sprintf(
            'DELETE FROM %s.grupos_por_usuario WHERE usuario_id = %d AND grupo_id = %d;',
            $keyspace,
            $currentId,
            $groupId
        );
        moduleWrite($container, implode("\n", $statements));
        moduleSuccess('Saliste del grupo y se retiraron tus respuestas a sus eventos.', '#groups');
    }

    if ($moduleAction === 'create_event') {
        $groupId = moduleId($_POST['group_id'] ?? null);
        $title = trim((string) ($_POST['title'] ?? ''));
        $location = trim((string) ($_POST['location'] ?? ''));
        $dateInput = (string) ($_POST['event_date'] ?? '');
        $eventDate = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $dateInput, new DateTimeZone('UTC'));
        if (
            $groupId === false
            || $title === '' || strlen($title) > 100
            || strlen($location) > 150
            ||             $eventDate === false
            || DateTimeImmutable::getLastErrors() !== false
            || $eventDate <= new DateTimeImmutable('now', new DateTimeZone('UTC'))
        ) {
            moduleFail('Indica un grupo tuyo, título, ubicación y una fecha futura válida.');
        }
        $myGroups = moduleRequiredRows(
            $container,
            sprintf(
                'SELECT JSON grupo_id, textAsBlob(nombre_grupo) AS nombre_grupo_hex FROM %s.grupos_por_usuario WHERE usuario_id = %d LIMIT 100;',
                $keyspace,
                $currentId
            )
        );
        $group = null;
        foreach ($myGroups as $candidate) {
            if ((int) ($candidate['grupo_id'] ?? 0) === $groupId) {
                $group = $candidate;
                break;
            }
        }
        if ($group === null) {
            moduleFail('Solo puedes crear eventos en un grupo del que formas parte.');
        }
        $eventId = random_int(1, 2000000000);
        $timestamp = $eventDate->format('Y-m-d\TH:i:s\Z');
        $groupName = (string) ($group['nombre_grupo'] ?? '');
        moduleWrite(
            $container,
            sprintf(
                "INSERT INTO %s.eventos_por_grupo (grupo_id, fecha_evento, evento_id, titulo, ubicacion) VALUES (%d, '%s', %d, '%s', '%s');\nINSERT INTO %s.asistentes_por_evento (evento_id, usuario_id, estado_asistente, username) VALUES (%d, %d, 'ASISTIRE', '%s');\nINSERT INTO %s.eventos_por_usuario (usuario_id, fecha_evento, evento_id, estado_asistencia, titulo_evento, ubicacion, nombre_grupo) VALUES (%d, '%s', %d, 'ASISTIRE', '%s', '%s', '%s');",
                $keyspace,
                $groupId,
                $timestamp,
                $eventId,
                cqlString($title),
                cqlString($location),
                $keyspace,
                $eventId,
                $currentId,
                cqlString($currentUsername),
                $keyspace,
                $currentId,
                $timestamp,
                $eventId,
                cqlString($title),
                cqlString($location),
                cqlString($groupName)
            )
        );
        moduleSuccess('Evento creado y añadido a tu agenda.', '#events');
    }

    if ($moduleAction === 'rsvp_event') {
        $groupId = moduleId($_POST['group_id'] ?? null);
        $eventId = moduleId($_POST['event_id'] ?? null);
        $attendance = (string) ($_POST['attendance'] ?? '');
        if (
            $groupId === false
            || $eventId === false
            || !in_array($attendance, ['ASISTIRE', 'NO_ASISTIRE'], true)
        ) {
            moduleFail('El evento o la respuesta no son válidos.');
        }
        $myGroups = moduleRequiredRows(
            $container,
            sprintf(
                'SELECT JSON grupo_id, textAsBlob(nombre_grupo) AS nombre_grupo_hex FROM %s.grupos_por_usuario WHERE usuario_id = %d LIMIT 100;',
                $keyspace,
                $currentId
            )
        );
        $group = null;
        foreach ($myGroups as $candidate) {
            if ((int) ($candidate['grupo_id'] ?? 0) === $groupId) {
                $group = $candidate;
                break;
            }
        }
        if ($group === null) {
            moduleFail('Solo puedes responder a eventos de tus grupos.');
        }
        $events = moduleRequiredRows(
            $container,
            sprintf(
                'SELECT JSON fecha_evento, evento_id, textAsBlob(titulo) AS titulo_hex, textAsBlob(ubicacion) AS ubicacion_hex FROM %s.eventos_por_grupo WHERE grupo_id = %d LIMIT 100;',
                $keyspace,
                $groupId
            )
        );
        $event = null;
        foreach ($events as $candidate) {
            if ((int) ($candidate['evento_id'] ?? 0) === $eventId) {
                $event = $candidate;
                break;
            }
        }
        if ($event === null) {
            moduleFail('No encontramos ese evento dentro del grupo.');
        }
        if (strtotime((string) $event['fecha_evento']) <= time()) {
            moduleFail('Ya no puedes cambiar asistencia a un evento que terminó.');
        }
        $timestamp = cqlString((string) $event['fecha_evento']);
        moduleWrite(
            $container,
            sprintf(
                "INSERT INTO %s.asistentes_por_evento (evento_id, usuario_id, estado_asistente, username) VALUES (%d, %d, '%s', '%s');\nINSERT INTO %s.eventos_por_usuario (usuario_id, fecha_evento, evento_id, estado_asistencia, titulo_evento, ubicacion, nombre_grupo) VALUES (%d, '%s', %d, '%s', '%s', '%s', '%s');",
                $keyspace,
                $eventId,
                $currentId,
                $attendance,
                cqlString($currentUsername),
                $keyspace,
                $currentId,
                $timestamp,
                $eventId,
                $attendance,
                cqlString((string) $event['titulo']),
                cqlString((string) $event['ubicacion']),
                cqlString((string) $group['nombre_grupo'])
            )
        );
        moduleSuccess('Tu respuesta al evento quedó guardada.', '#events');
    }

    if ($moduleAction === 'create_report') {
        $targetType = (string) ($_POST['target_type'] ?? '');
        $targetValue = trim((string) ($_POST['target_value'] ?? ''));
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if (!in_array($targetType, ['usuario', 'publicacion', 'grupo'], true) || $targetValue === '' || strlen($reason) < 5 || strlen($reason) > 500) {
            moduleFail('El reporte debe indicar un objetivo y un motivo de 5 a 500 caracteres.');
        }
        $targetId = 0;
        if ($targetType === 'usuario') {
            $target = moduleLookupUser($container, $keyspace, strtolower($targetValue));
            $targetId = (int) ($target['id'] ?? 0);
        } elseif ($targetType === 'publicacion') {
            $targetId = moduleId($targetValue) ?: 0;
            if ($targetId > 0) {
                $targetRows = moduleRequiredRows(
                    $container,
                    sprintf('SELECT JSON post_id FROM %s.posts_por_id WHERE post_id = %d;', $keyspace, $targetId)
                );
                if ($targetRows === []) {
                    $targetId = 0;
                }
            }
        } else {
            $category = trim((string) ($_POST['category'] ?? ''));
            $targetId = moduleId($targetValue) ?: 0;
            if ($targetId > 0 && $category !== '') {
                $targetRows = moduleRequiredRows(
                    $container,
                    sprintf(
                        "SELECT JSON grupo_id FROM %s.grupos_por_categoria WHERE categoria = '%s' LIMIT 100;",
                        $keyspace,
                        cqlString($category)
                    )
                );
                $found = false;
                foreach ($targetRows as $row) {
                    if ((int) ($row['grupo_id'] ?? 0) === $targetId) {
                        $found = true;
                    }
                }
                if (!$found) {
                    $targetId = 0;
                }
            }
        }
        if ($targetId < 1 || ($targetType === 'usuario' && $targetId === $currentId)) {
            moduleFail('No encontramos el objetivo del reporte o no puedes reportar tu propia cuenta.');
        }
        $reportId = random_int(1, 2000000000);
        moduleWrite(
            $container,
            sprintf(
                "INSERT INTO %s.reportes_por_estado (estado_resolucion, reporte_id, tipo_objetivo, objetivo_id, reportante_id, reportante_username, motivo) VALUES ('PENDIENTE', %d, '%s', %d, %d, '%s', '%s');",
                $keyspace,
                $reportId,
                cqlString($targetType),
                $targetId,
                $currentId,
                cqlString($currentUsername),
                cqlString($reason)
            )
        );
        moduleSuccess('Reporte enviado al equipo de moderación.', '#reports');
    }

    if ($moduleAction === 'resolve_report') {
        $adminUsername = getenv('SPACEHEY_ADMIN_USERNAME') ?: '';
        if ($adminUsername === '' || !hash_equals(strtolower($adminUsername), strtolower($currentUsername))) {
            moduleFail('La moderación requiere configurar SPACEHEY_ADMIN_USERNAME para una cuenta administradora.');
        }
        $reportId = moduleId($_POST['report_id'] ?? null);
        if ($reportId === false) {
            moduleFail('El reporte seleccionado no es válido.');
        }
        $reports = moduleRequiredRows(
            $container,
            sprintf(
                "SELECT JSON reporte_id, objetivo_id, reportante_id, textAsBlob(tipo_objetivo) AS tipo_objetivo_hex, textAsBlob(reportante_username) AS reportante_username_hex, textAsBlob(motivo) AS motivo_hex FROM %s.reportes_por_estado WHERE estado_resolucion = 'PENDIENTE' LIMIT 100;",
                $keyspace
            )
        );
        $report = null;
        foreach ($reports as $candidate) {
            if ((int) ($candidate['reporte_id'] ?? 0) === $reportId) {
                $report = $candidate;
                break;
            }
        }
        if ($report === null) {
            moduleFail('El reporte ya fue resuelto o no existe.');
        }
        moduleWrite(
            $container,
            sprintf(
                "DELETE FROM %s.reportes_por_estado WHERE estado_resolucion = 'PENDIENTE' AND reporte_id = %d;\nINSERT INTO %s.reportes_por_estado (estado_resolucion, reporte_id, tipo_objetivo, objetivo_id, reportante_id, reportante_username, motivo) VALUES ('RESUELTO', %d, '%s', %d, %d, '%s', '%s');",
                $keyspace,
                $reportId,
                $keyspace,
                $reportId,
                cqlString((string) $report['tipo_objetivo']),
                (int) $report['objetivo_id'],
                (int) $report['reportante_id'],
                cqlString((string) $report['reportante_username']),
                cqlString((string) $report['motivo'])
            )
        );
        moduleSuccess('Reporte marcado como resuelto.', '#reports');
    }

    moduleFail('No reconozco esa acción del módulo.');
}

if (($action ?? '') === 'module_action') {
    if ($user === null) {
        moduleFail('Inicia sesión para usar los módulos sociales.');
    }
    moduleProcessAction($containerName, $keyspace, $user);
}

$moduleUserId = (int) $user['id'];
$moduleUsername = (string) $user['username'];
$moduleDataError = false;
$moduleCommunityRows = moduleRows(
    $containerName,
    sprintf(
        'SELECT JSON textAsBlob(comunidad) AS comunidad_hex, fecha_registro FROM %s.comunidad_por_usuario WHERE usuario_id = %d LIMIT 50;',
        $keyspace,
        $moduleUserId
    )
);
$moduleFriends = moduleRows(
    $containerName,
    sprintf(
        "SELECT JSON amigo_id, textAsBlob(amigo_username) AS amigo_username_hex, textAsBlob(email) AS email_hex, textAsBlob(bio) AS bio_hex FROM %s.usuarios_amigos_por_username WHERE username = '%s' LIMIT 100;",
        $keyspace,
        cqlString($moduleUsername)
    )
);
$moduleTopFriends = moduleRows(
    $containerName,
    sprintf(
        "SELECT JSON posicion, amigo_id, textAsBlob(amigo_username) AS amigo_username_hex FROM %s.top_amigos_por_usuario WHERE username = '%s' LIMIT 10;",
        $keyspace,
        cqlString($moduleUsername)
    )
);
$moduleIncomingRequests = moduleRows(
    $containerName,
    sprintf(
        'SELECT JSON fecha_envio, solicitud_id, textAsBlob(estatus) AS estatus_hex, textAsBlob(emisor_username) AS emisor_username_hex FROM %s.solicitudes_por_receptor WHERE receptor_id = %d LIMIT 50;',
        $keyspace,
        $moduleUserId
    )
);
$moduleOutgoingRequests = moduleRows(
    $containerName,
    sprintf(
        'SELECT JSON fecha_envio, solicitud_id, receptor_id, textAsBlob(estatus) AS estatus_hex, textAsBlob(receptor_username) AS receptor_username_hex FROM %s.solicitudes_por_emisor WHERE emisor_id = %d LIMIT 50;',
        $keyspace,
        $moduleUserId
    )
);
$moduleBlocked = moduleRows(
    $containerName,
    sprintf(
        "SELECT JSON bloqueado_usuario_id, textAsBlob(motivo) AS motivo_hex FROM %s.bloqueados_por_usuario WHERE username = '%s' LIMIT 100;",
        $keyspace,
        cqlString($moduleUsername)
    )
);
$moduleAlbums = moduleRows(
    $containerName,
    sprintf(
        'SELECT JSON album_id, fecha_creacion, textAsBlob(titulo) AS titulo_hex FROM %s.albumes_por_usuario WHERE usuario_id = %d LIMIT 50;',
        $keyspace,
        $moduleUserId
    )
);
foreach ($moduleAlbums as &$albumRow) {
    $albumRow['photos'] = moduleRows(
        $containerName,
        sprintf(
            'SELECT JSON foto_id, textAsBlob(ruta_archivo) AS ruta_archivo_hex, textAsBlob(descripcion) AS descripcion_hex FROM %s.fotos_por_album WHERE album_id = %d LIMIT 100;',
            $keyspace,
            (int) ($albumRow['album_id'] ?? 0)
        )
    );
}
unset($albumRow);

$moduleConversations = moduleRows(
    $containerName,
    sprintf(
        'SELECT JSON fecha_creacion, conversacion_id, textAsBlob(tipo) AS tipo_hex FROM %s.conversaciones_por_usuario WHERE usuario_id = %d LIMIT 30;',
        $keyspace,
        $moduleUserId
    )
);
foreach ($moduleConversations as &$conversationRow) {
    $conversationId = (int) ($conversationRow['conversacion_id'] ?? 0);
    $conversationRow['participants'] = moduleRows(
        $containerName,
        sprintf(
            'SELECT JSON usuario_id, textAsBlob(username) AS username_hex FROM %s.participantes_por_conversacion WHERE conversacion_id = %d LIMIT 50;',
            $keyspace,
            $conversationId
        )
    );
    $conversationRow['messages'] = moduleRows(
        $containerName,
        sprintf(
            'SELECT JSON fecha_envio, mensaje_id, emisor_id, textAsBlob(emisor_username) AS emisor_username_hex, textAsBlob(contenido) AS contenido_hex, leido FROM %s.mensajes_por_conversacion WHERE conversacion_id = %d ORDER BY fecha_envio DESC LIMIT 50;',
            $keyspace,
            $conversationId
        )
    );
}
unset($conversationRow);

$moduleNotifications = moduleRows(
    $containerName,
    sprintf(
        'SELECT JSON fecha_alerta, notificacion_id, vista, textAsBlob(tipo_alerta) AS tipo_alerta_hex, referencia_id FROM %s.notificacion_por_usuario WHERE usuario_destino_id = %d LIMIT 30;',
        $keyspace,
        $moduleUserId
    )
);
$moduleGroups = moduleRows(
    $containerName,
    sprintf(
        'SELECT JSON grupo_id, textAsBlob(nombre_grupo) AS nombre_grupo_hex, textAsBlob(categoria) AS categoria_hex, textAsBlob(rol_miembro) AS rol_miembro_hex FROM %s.grupos_por_usuario WHERE usuario_id = %d LIMIT 100;',
        $keyspace,
        $moduleUserId
    )
);
$browseCategory = substr(trim((string) ($_GET['category'] ?? 'General')), 0, 60);
$moduleBrowseGroups = moduleRows(
    $containerName,
    sprintf(
        "SELECT JSON grupo_id, textAsBlob(nombre) AS nombre_hex, textAsBlob(descripcion) AS descripcion_hex FROM %s.grupos_por_categoria WHERE categoria = '%s' LIMIT 100;",
        $keyspace,
        cqlString($browseCategory)
    )
);
$moduleEvents = [];
foreach ($moduleGroups as $moduleGroup) {
    $events = moduleRows(
        $containerName,
        sprintf(
            'SELECT JSON fecha_evento, evento_id, textAsBlob(titulo) AS titulo_hex, textAsBlob(ubicacion) AS ubicacion_hex FROM %s.eventos_por_grupo WHERE grupo_id = %d LIMIT 50;',
            $keyspace,
            (int) ($moduleGroup['grupo_id'] ?? 0)
        )
    );
    foreach ($events as $event) {
        if (strtotime((string) ($event['fecha_evento'] ?? '')) <= time()) {
            continue;
        }
        $event['grupo_id'] = (int) ($moduleGroup['grupo_id'] ?? 0);
        $event['nombre_grupo'] = (string) ($moduleGroup['nombre_grupo'] ?? '');
        $moduleEvents[] = $event;
    }
}
$moduleReports = [];
$moduleAdminUsername = getenv('SPACEHEY_ADMIN_USERNAME') ?: '';
if ($moduleAdminUsername !== '' && hash_equals(strtolower($moduleAdminUsername), strtolower($moduleUsername))) {
    $moduleReports = moduleRows(
        $containerName,
        "SELECT JSON reporte_id, objetivo_id, reportante_id, textAsBlob(tipo_objetivo) AS tipo_objetivo_hex, textAsBlob(reportante_username) AS reportante_username_hex, textAsBlob(motivo) AS motivo_hex FROM {$keyspace}.reportes_por_estado WHERE estado_resolucion = 'PENDIENTE' LIMIT 100;"
    );
}
$moduleFlashType = in_array($flash['type'] ?? '', ['success', 'error'], true) ? $flash['type'] : 'success';
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Funciones sociales · SpaceHey</title>
  <link rel="stylesheet" href="social.css">
  <link rel="stylesheet" href="modules.css">
</head>
<body>
  <header class="site-header">
    <div class="header-inner">
      <a class="brand" href="index.php" aria-label="SpaceHey, inicio"><span class="brand-mark">s</span><span>spacehey</span></a>
      <nav class="main-nav" aria-label="Navegación principal">
        <a class="nav-link" href="index.php">Inicio</a>
        <a class="nav-link active" href="index.php?page=modulos">Funciones sociales</a>
        <a class="nav-link" href="index.php?page=consultas">Consultas Q1–Q28</a>
      </nav>
      <div class="account-menu">
        <span class="account-name">@<?= h($moduleUsername) ?></span>
        <form method="post" action="index.php">
          <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
          <input type="hidden" name="action" value="logout">
          <button class="text-button" type="submit">Cerrar sesión</button>
        </form>
      </div>
    </div>
  </header>

  <?php if ($flash !== null): ?>
    <div class="flash <?= h($moduleFlashType) ?>" role="status"><?= h($flash['message'] ?? '') ?></div>
  <?php endif; ?>

  <main class="modules-page">
    <header class="modules-heading">
      <div><span class="eyebrow">TU ESPACIO SOCIAL</span><h1>Funciones de SpaceHey</h1><p>Conecta con personas, comparte contenido, conversa y participa en comunidades.</p></div>
      <span class="connection-chip <?= $databaseOnline ? 'online' : 'offline' ?>"><i></i><?= $databaseOnline ? 'Cassandra conectada' : 'Sin conexión' ?></span>
    </header>

    <nav class="module-jump" aria-label="Secciones de funciones">
      <a href="#community">Cuenta</a><a href="#relations">Amistades</a><a href="#content">Contenido</a><a href="#messages">Mensajes</a><a href="#groups">Grupos y eventos</a><a href="#reports">Reportes</a>
    </nav>

    <?php if (!$databaseOnline): ?>
      <div class="inline-alert error">Cassandra no está disponible. Las funciones de escritura están deshabilitadas hasta que vuelva la conexión.</div>
    <?php elseif ($moduleDataError): ?>
      <div class="inline-alert error">Una o más secciones no pudieron cargarse. Consulta el registro del servidor y vuelve a intentar.</div>
    <?php endif; ?>

    <section class="module-section" id="community">
      <header class="module-section-heading"><span>M1</span><div><h2>Cuenta y comunidades</h2><p>Únete a comunidades y consulta el historial reciente de acceso.</p></div></header>
      <div class="module-columns">
        <section class="module-card">
          <h3>Mis comunidades</h3>
          <?php if ($moduleCommunityRows === []): ?><p class="module-empty">Aún no tienes comunidades registradas.</p><?php else: ?>
            <ul class="module-list">
              <?php foreach ($moduleCommunityRows as $communityRow): ?>
                <li><span><strong><?= h($communityRow['comunidad'] ?? '') ?></strong><small>Desde <?= h($communityRow['fecha_registro'] ?? '') ?></small></span>
                  <?php if (($communityRow['comunidad'] ?? '') !== 'SpaceHey'): ?>
                    <form method="post" action="index.php?page=modulos#community">
                      <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="leave_community"><input type="hidden" name="community" value="<?= h($communityRow['comunidad'] ?? '') ?>">
                      <button class="button subtle" type="submit">Salir</button>
                    </form>
                  <?php endif; ?>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
          <form class="module-form compact" method="post" action="index.php?page=modulos#community">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="join_community">
            <label>Unirme a una comunidad<input name="community" maxlength="100" placeholder="Música, Diseño..." required></label><button class="button primary" type="submit" <?= !$databaseOnline ? 'disabled' : '' ?>>Unirme</button>
          </form>
        </section>
        <section class="module-card">
          <h3>Sesiones recientes</h3>
          <?php $sessionRows = moduleRows($containerName, sprintf('SELECT JSON fecha_inicio, sesion_id, textAsBlob(ip_origen) AS ip_origen_hex, textAsBlob(nodo_conexion) AS nodo_conexion_hex FROM %s.sesiones_por_usuario WHERE usuario_id = %d LIMIT 10;', $keyspace, $moduleUserId)); ?>
          <?php if ($sessionRows === []): ?><p class="module-empty">Todavía no hay sesiones registradas.</p><?php else: ?>
            <ul class="module-list"><?php foreach ($sessionRows as $sessionRow): ?><li><span><strong><?= h($sessionRow['nodo_conexion'] ?? 'Web') ?></strong><small><?= h($sessionRow['fecha_inicio'] ?? '') ?> · <?= h($sessionRow['ip_origen'] ?? '') ?></small></span></li><?php endforeach; ?></ul>
          <?php endif; ?>
        </section>
      </div>
    </section>

    <section class="module-section" id="relations">
      <header class="module-section-heading"><span>M2</span><div><h2>Amistades y privacidad</h2><p>Envía y responde solicitudes, destaca amistades y bloquea cuentas.</p></div></header>
      <div class="module-columns">
        <section class="module-card">
          <h3>Enviar solicitud</h3>
          <form class="module-form" method="post" action="index.php?page=modulos#relations">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="send_friend_request">
            <label>Nombre de usuario<input name="target_username" maxlength="24" pattern="[a-zA-Z0-9._\-]{3,24}" required></label><button class="button primary" type="submit" <?= !$databaseOnline ? 'disabled' : '' ?>>Enviar solicitud</button>
          </form>
          <h3 class="subheading">Solicitudes recibidas</h3>
          <?php $pendingRequests = array_values(array_filter($moduleIncomingRequests, static fn(array $row): bool => strtoupper((string) ($row['estatus'] ?? '')) === 'PENDIENTE')); ?>
          <?php if ($pendingRequests === []): ?><p class="module-empty">No tienes solicitudes pendientes.</p><?php else: ?>
            <ul class="module-list"><?php foreach ($pendingRequests as $request): ?><li><span><strong>@<?= h($request['emisor_username'] ?? '') ?></strong><small><?= h($request['fecha_envio'] ?? '') ?></small></span>
              <div class="inline-actions"><?php foreach (['accept' => 'Aceptar', 'reject' => 'Rechazar'] as $decision => $label): ?>
                <form method="post" action="index.php?page=modulos#relations"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="respond_friend_request"><input type="hidden" name="request_id" value="<?= h($request['solicitud_id'] ?? '') ?>"><input type="hidden" name="decision" value="<?= h($decision) ?>"><button class="button <?= $decision === 'accept' ? 'primary' : 'subtle' ?>" type="submit"><?= h($label) ?></button></form>
              <?php endforeach; ?></div>
            </li><?php endforeach; ?></ul>
          <?php endif; ?>
          <?php if ($moduleOutgoingRequests !== []): ?><h3 class="subheading">Solicitudes enviadas</h3><ul class="module-list"><?php foreach ($moduleOutgoingRequests as $request): ?><li><span><strong>@<?= h($request['receptor_username'] ?? '') ?></strong><small><?= h($request['estatus'] ?? '') ?></small></span></li><?php endforeach; ?></ul><?php endif; ?>
        </section>
        <section class="module-card">
          <h3>Mis amistades</h3>
          <?php if ($moduleFriends === []): ?><p class="module-empty">Cuando acepten una solicitud, tus amistades aparecerán aquí.</p><?php else: ?>
            <ul class="module-list"><?php foreach ($moduleFriends as $friend): ?><li><span><strong>@<?= h($friend['amigo_username'] ?? '') ?></strong><small><?= h($friend['bio'] ?? '') ?></small></span><form class="inline-form" method="post" action="index.php?page=modulos#relations"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="set_top_friend"><input type="hidden" name="friend_id" value="<?= h($friend['amigo_id'] ?? '') ?>"><select name="position" aria-label="Posición de mejor amigo"><?php for ($position = 1; $position <= 10; $position++): ?><option value="<?= $position ?>"><?= $position ?></option><?php endfor; ?></select><button class="button subtle" type="submit">Destacar</button></form></li><?php endforeach; ?></ul>
          <?php endif; ?>
          <?php if ($moduleTopFriends !== []): ?><h3 class="subheading">Mejores amigos</h3><ol class="top-friends"><?php foreach ($moduleTopFriends as $friend): ?><li><?= h($friend['posicion'] ?? '') ?>. @<?= h($friend['amigo_username'] ?? '') ?></li><?php endforeach; ?></ol><?php endif; ?>
          <h3 class="subheading">Bloquear cuenta</h3>
          <form class="module-form compact" method="post" action="index.php?page=modulos#relations">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="block_user">
            <label>Usuario<input name="target_username" maxlength="24" pattern="[a-zA-Z0-9._\-]{3,24}" required></label><label>Motivo (opcional)<input name="reason" maxlength="200"></label><button class="button danger" type="submit" <?= !$databaseOnline ? 'disabled' : '' ?>>Bloquear</button>
          </form>
          <?php if ($moduleBlocked !== []): ?><h3 class="subheading">Cuentas bloqueadas</h3><ul class="module-list"><?php foreach ($moduleBlocked as $blocked): ?><li><span><strong>ID <?= h($blocked['bloqueado_usuario_id'] ?? '') ?></strong><small><?= h($blocked['motivo'] ?? '') ?></small></span><form method="post" action="index.php?page=modulos#relations"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="unblock_user"><input type="hidden" name="target_id" value="<?= h($blocked['bloqueado_usuario_id'] ?? '') ?>"><button class="button subtle" type="submit">Desbloquear</button></form></li><?php endforeach; ?></ul><?php endif; ?>
        </section>
      </div>
    </section>

    <section class="module-section" id="content">
      <header class="module-section-heading"><span>M3</span><div><h2>Reacciones, etiquetas y álbumes</h2><p>Las publicaciones se crean desde Inicio. Aquí puedes reaccionar, etiquetar y subir fotos.</p></div></header>
      <div class="module-columns">
        <section class="module-card">
          <h3>Reaccionar a una publicación</h3>
          <form class="module-form" method="post" action="index.php?page=modulos#content">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="react_post">
            <label>ID de publicación<input name="post_id" type="number" min="1" required></label><label>Reacción<select name="reaction"><option>Me gusta</option><option>Me encanta</option><option>Apoyo</option></select></label><button class="button primary" type="submit" <?= !$databaseOnline ? 'disabled' : '' ?>>Reaccionar</button>
          </form>
          <h3 class="subheading">Etiquetar en una publicación pública tuya</h3>
          <form class="module-form" method="post" action="index.php?page=modulos#content">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="tag_post">
            <label>ID de publicación<input name="post_id" type="number" min="1" required></label><label>Usuario a etiquetar<input name="target_username" maxlength="24" required></label><button class="button primary" type="submit" <?= !$databaseOnline ? 'disabled' : '' ?>>Etiquetar</button>
          </form>
          <h3 class="subheading">Crear álbum</h3>
          <form class="module-form compact" method="post" action="index.php?page=modulos#content">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="create_album">
            <label>Título del álbum<input name="title" maxlength="100" required></label><button class="button primary" type="submit" <?= !$databaseOnline ? 'disabled' : '' ?>>Crear álbum</button>
          </form>
        </section>
        <section class="module-card">
          <h3>Mis álbumes</h3>
          <?php if ($moduleAlbums === []): ?><p class="module-empty">Todavía no has creado álbumes.</p><?php else: ?>
            <?php foreach ($moduleAlbums as $album): ?><div class="album-block"><div class="album-title"><strong><?= h($album['titulo'] ?? '') ?></strong><small>ID <?= h($album['album_id'] ?? '') ?> · <?= h($album['fecha_creacion'] ?? '') ?></small></div>
              <form class="module-form compact upload-form" method="post" enctype="multipart/form-data" action="index.php?page=modulos#content">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="upload_photo"><input type="hidden" name="album_id" value="<?= h($album['album_id'] ?? '') ?>">
                <label>Foto (JPEG, PNG o WebP, máximo 5 MB)<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required></label><label>Descripción<input name="description" maxlength="200"></label><button class="button primary" type="submit" <?= !$databaseOnline ? 'disabled' : '' ?>>Subir foto</button>
              </form>
              <?php if (($album['photos'] ?? []) !== []): ?><div class="photo-grid"><?php foreach ($album['photos'] as $photo): ?><figure><img src="<?= h($photo['ruta_archivo'] ?? '') ?>" alt="<?= h($photo['descripcion'] ?? '') ?>" loading="lazy"><figcaption><?= h($photo['descripcion'] ?? '') ?></figcaption></figure><?php endforeach; ?></div><?php endif; ?>
            </div><?php endforeach; ?>
          <?php endif; ?>
        </section>
      </div>
    </section>

    <section class="module-section" id="messages">
      <header class="module-section-heading"><span>M4</span><div><h2>Mensajes y notificaciones</h2><p>Inicia conversaciones directas y gestiona las notificaciones recibidas.</p></div></header>
      <section class="module-card">
        <h3>Iniciar una conversación</h3>
        <form class="module-form message-start" method="post" action="index.php?page=modulos#messages">
          <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="start_conversation">
          <label>Usuario<input name="target_username" maxlength="24" required></label><label>Primer mensaje<textarea name="message" maxlength="2000" rows="2" required></textarea></label><button class="button primary" type="submit" <?= !$databaseOnline ? 'disabled' : '' ?>>Enviar mensaje</button>
        </form>
        <h3 class="subheading">Conversaciones</h3>
        <?php if ($moduleConversations === []): ?><p class="module-empty">Aún no tienes conversaciones.</p><?php else: ?>
          <div class="conversation-list"><?php foreach ($moduleConversations as $conversation): ?>
            <article class="conversation-card"><header><strong>Conversación <?= h($conversation['conversacion_id'] ?? '') ?></strong><small><?= h($conversation['fecha_creacion'] ?? '') ?></small></header>
              <p class="participant-list">Participantes: <?php foreach (($conversation['participants'] ?? []) as $participant): ?>@<?= h($participant['username'] ?? '') ?> <?= h((int) ($participant['usuario_id'] ?? 0) === $moduleUserId ? '(tú)' : '') ?> <?php endforeach; ?></p>
              <div class="message-history"><?php foreach (array_reverse($conversation['messages'] ?? []) as $message): ?><p class="<?= (int) ($message['emisor_id'] ?? 0) === $moduleUserId ? 'sent' : 'received' ?>"><strong><?= h($message['emisor_username'] ?? '') ?>:</strong> <?= nl2br(h($message['contenido'] ?? '')) ?><small><?= h($message['fecha_envio'] ?? '') ?><?= ($message['leido'] ?? false) ? ' · leído' : '' ?></small></p><?php endforeach; ?></div>
              <div class="conversation-actions">
                <form class="module-form compact" method="post" action="index.php?page=modulos#messages"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="send_message"><input type="hidden" name="conversation_id" value="<?= h($conversation['conversacion_id'] ?? '') ?>"><label>Responder<input name="message" maxlength="2000" required></label><button class="button primary" type="submit" <?= !$databaseOnline ? 'disabled' : '' ?>>Enviar</button></form>
                <form method="post" action="index.php?page=modulos#messages"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="mark_conversation_read"><input type="hidden" name="conversation_id" value="<?= h($conversation['conversacion_id'] ?? '') ?>"><button class="button subtle" type="submit">Marcar como leído</button></form>
              </div>
            </article>
          <?php endforeach; ?></div>
        <?php endif; ?>
        <h3 class="subheading" id="notifications">Notificaciones</h3>
        <?php if ($moduleNotifications === []): ?><p class="module-empty">No tienes notificaciones.</p><?php else: ?><ul class="module-list"><?php foreach ($moduleNotifications as $notification): ?><li><span><strong><?= h($notification['tipo_alerta'] ?? '') ?> · ref. <?= h($notification['referencia_id'] ?? '') ?></strong><small><?= h($notification['fecha_alerta'] ?? '') ?> · <?= ($notification['vista'] ?? false) ? 'Leída' : 'Sin leer' ?></small></span><?php if (!($notification['vista'] ?? false)): ?><form method="post" action="index.php?page=modulos#notifications"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="mark_notification_read"><input type="hidden" name="notification_id" value="<?= h($notification['notificacion_id'] ?? '') ?>"><button class="button subtle" type="submit">Marcar leída</button></form><?php endif; ?></li><?php endforeach; ?></ul><?php endif; ?>
      </section>
    </section>

    <section class="module-section" id="groups">
      <header class="module-section-heading"><span>M5</span><div><h2>Grupos y eventos</h2><p>Crea grupos, únete a otros, organiza eventos y confirma asistencia.</p></div></header>
      <div class="module-columns">
        <section class="module-card">
          <h3>Crear grupo</h3>
          <form class="module-form" method="post" action="index.php?page=modulos#groups">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="create_group">
            <label>Nombre<input name="name" maxlength="100" required></label><label>Categoría<input name="category" maxlength="60" required></label><label>Descripción<textarea name="description" maxlength="500" rows="3"></textarea></label><button class="button primary" type="submit" <?= !$databaseOnline ? 'disabled' : '' ?>>Crear grupo</button>
          </form>
          <h3 class="subheading">Explorar por categoría</h3>
          <form class="module-form compact" method="get" action="index.php#groups"><input type="hidden" name="page" value="modulos"><label>Categoría<input name="category" maxlength="60" value="<?= h($browseCategory) ?>"></label><button class="button subtle" type="submit">Buscar</button></form>
          <?php if ($moduleBrowseGroups === []): ?><p class="module-empty">No hay grupos en esta categoría todavía.</p><?php else: ?><ul class="module-list"><?php foreach ($moduleBrowseGroups as $group): ?><li><span><strong><?= h($group['nombre'] ?? '') ?></strong><small><?= h($group['descripcion'] ?? '') ?> · ID <?= h($group['grupo_id'] ?? '') ?></small></span><form method="post" action="index.php?page=modulos#groups"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="join_group"><input type="hidden" name="category" value="<?= h($browseCategory) ?>"><input type="hidden" name="group_id" value="<?= h($group['grupo_id'] ?? '') ?>"><button class="button primary" type="submit">Unirme</button></form></li><?php endforeach; ?></ul><?php endif; ?>
        </section>
        <section class="module-card">
          <h3>Mis grupos</h3>
          <?php if ($moduleGroups === []): ?><p class="module-empty">Todavía no formas parte de grupos.</p><?php else: ?><ul class="module-list"><?php foreach ($moduleGroups as $group): ?><li><span><strong><?= h($group['nombre_grupo'] ?? '') ?></strong><small><?= h($group['categoria'] ?? '') ?> · <?= h($group['rol_miembro'] ?? '') ?> · ID <?= h($group['grupo_id'] ?? '') ?></small></span><?php if (($group['rol_miembro'] ?? '') !== 'administrador'): ?><form method="post" action="index.php?page=modulos#groups"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="leave_group"><input type="hidden" name="group_id" value="<?= h($group['grupo_id'] ?? '') ?>"><button class="button subtle" type="submit">Salir del grupo</button></form><?php endif; ?></li><?php endforeach; ?></ul><?php endif; ?>
          <h3 class="subheading">Crear evento en uno de mis grupos</h3>
          <?php if ($moduleGroups === []): ?><p class="module-empty">Primero crea un grupo o únete a uno.</p><?php else: ?>
            <form class="module-form" method="post" action="index.php?page=modulos#events">
              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="create_event">
              <label>Grupo<select name="group_id"><?php foreach ($moduleGroups as $group): ?><option value="<?= h($group['grupo_id'] ?? '') ?>"><?= h($group['nombre_grupo'] ?? '') ?></option><?php endforeach; ?></select></label><label>Título<input name="title" maxlength="100" required></label><label>Ubicación<input name="location" maxlength="150"></label><label>Fecha y hora (UTC)<input type="datetime-local" name="event_date" required></label><button class="button primary" type="submit" <?= !$databaseOnline ? 'disabled' : '' ?>>Crear evento</button>
            </form>
          <?php endif; ?>
        </section>
      </div>
      <section class="module-card event-card">
        <h3>Próximos eventos de mis grupos</h3>
        <?php if ($moduleEvents === []): ?><p class="module-empty">No hay eventos programados en tus grupos.</p><?php else: ?><ul class="module-list"><?php foreach ($moduleEvents as $event): ?><li><span><strong><?= h($event['titulo'] ?? '') ?></strong><small><?= h($event['nombre_grupo']) ?> · <?= h($event['fecha_evento'] ?? '') ?> · <?= h($event['ubicacion'] ?? '') ?> · ID <?= h($event['evento_id'] ?? '') ?></small></span><form class="inline-form" method="post" action="index.php?page=modulos#events"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="rsvp_event"><input type="hidden" name="group_id" value="<?= h($event['grupo_id']) ?>"><input type="hidden" name="event_id" value="<?= h($event['evento_id'] ?? '') ?>"><select name="attendance" aria-label="Asistencia"><option value="ASISTIRE">Asistiré</option><option value="NO_ASISTIRE">No asistiré</option></select><button class="button subtle" type="submit">Guardar respuesta</button></form></li><?php endforeach; ?></ul><?php endif; ?>
      </section>
    </section>

    <section class="module-section" id="reports">
      <header class="module-section-heading"><span>M5</span><div><h2>Reportes y moderación</h2><p>Envía un reporte; solo una cuenta administradora configurada puede resolverlo.</p></div></header>
      <div class="module-columns">
        <section class="module-card">
          <h3>Enviar reporte</h3>
          <form class="module-form" method="post" action="index.php?page=modulos#reports">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="create_report">
            <label>Tipo de objetivo<select name="target_type"><option value="usuario">Usuario</option><option value="publicacion">Publicación</option><option value="grupo">Grupo</option></select></label><label>Usuario o ID<input name="target_value" required></label><label>Categoría (solo al reportar un grupo)<input name="category" maxlength="60"></label><label>Motivo<textarea name="reason" minlength="5" maxlength="500" rows="3" required></textarea></label><button class="button danger" type="submit" <?= !$databaseOnline ? 'disabled' : '' ?>>Enviar reporte</button>
          </form>
        </section>
        <section class="module-card">
          <h3>Cola de moderación</h3>
          <?php if ($moduleAdminUsername === ''): ?><p class="module-empty">Configura la variable de entorno <code>SPACEHEY_ADMIN_USERNAME</code> con el nombre de la cuenta administradora para habilitar la resolución de reportes.</p>
          <?php elseif (!hash_equals(strtolower($moduleAdminUsername), strtolower($moduleUsername))): ?><p class="module-empty">La cola solo está disponible para la cuenta moderadora configurada.</p>
          <?php elseif ($moduleReports === []): ?><p class="module-empty">No hay reportes pendientes.</p>
          <?php else: ?><ul class="module-list"><?php foreach ($moduleReports as $report): ?><li><span><strong><?= h($report['tipo_objetivo'] ?? '') ?> #<?= h($report['objetivo_id'] ?? '') ?></strong><small>Reportado por @<?= h($report['reportante_username'] ?? '') ?> · <?= h($report['motivo'] ?? '') ?></small></span><form method="post" action="index.php?page=modulos#reports"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="module_action"><input type="hidden" name="module_action" value="resolve_report"><input type="hidden" name="report_id" value="<?= h($report['reporte_id'] ?? '') ?>"><button class="button primary" type="submit">Resolver</button></form></li><?php endforeach; ?></ul><?php endif; ?>
        </section>
      </div>
    </section>
    <p class="modules-note">Las acciones se guardan en las tablas Cassandra del esquema; las opciones visibles dependen de que existan cuentas, amistades, grupos y contenido.</p>
  </main>
</body>
</html>
