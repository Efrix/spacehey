<?php
$userId = (int) $user['id'];
$username = (string) $user['username'];
$email = (string) $user['email'];
$queryParams = [
    'post_id' => max(0, (int) ($_GET['post_id'] ?? 0)),
    'album_id' => max(0, (int) ($_GET['album_id'] ?? 0)),
    'conversation_id' => max(0, (int) ($_GET['conversation_id'] ?? 0)),
    'group_id' => max(0, (int) ($_GET['group_id'] ?? 0)),
    'event_id' => max(0, (int) ($_GET['event_id'] ?? 0)),
    'community' => substr(trim((string) ($_GET['community'] ?? 'SpaceHey')), 0, 100),
    'category' => substr(trim((string) ($_GET['category'] ?? 'General')), 0, 100),
    'report_status' => substr(trim((string) ($_GET['report_status'] ?? 'pendiente')), 0, 50),
];

$queries = [
    'Q1' => ['m1', 'Cuenta por correo', 'usuarios_por_email',
        sprintf("SELECT JSON email, usuario_id, estado_cuenta, textAsBlob(comunidad) AS comunidad_hex FROM %s.usuarios_por_email WHERE email = '%s';", $keyspace, cqlString($email))],
    'Q2' => ['m1', 'Perfil por usuario', 'perfiles_por_usuario_id',
        sprintf('SELECT JSON usuario_id, textAsBlob(username) AS username_hex, textAsBlob(bio) AS bio_hex, textAsBlob(tema_css) AS tema_css_hex, textAsBlob(cancion_perfil) AS cancion_perfil_hex, fecha_registro FROM %s.perfiles_por_usuario_id WHERE usuario_id = %d;', $keyspace, $userId)],
    'Q3' => ['m1', 'Comunidades del usuario', 'comunidad_por_usuario',
        sprintf('SELECT JSON usuario_id, textAsBlob(comunidad) AS comunidad_hex, fecha_registro, textAsBlob(username) AS username_hex FROM %s.comunidad_por_usuario WHERE usuario_id = %d LIMIT 50;', $keyspace, $userId)],
    'Q4' => ['m1', 'Miembros por comunidad', 'usuarios_por_comunidad',
        sprintf("SELECT JSON textAsBlob(comunidad) AS comunidad_hex, fecha_registro, usuario_id, textAsBlob(username) AS username_hex FROM %s.usuarios_por_comunidad WHERE comunidad = '%s' LIMIT 50;", $keyspace, cqlString($queryParams['community']))],
    'Q4S' => ['m1', 'Sesiones del usuario', 'sesiones_por_usuario',
        sprintf('SELECT JSON usuario_id, fecha_inicio, sesion_id, textAsBlob(ip_origen) AS ip_origen_hex, textAsBlob(nodo_conexion) AS nodo_conexion_hex, textAsBlob(username) AS username_hex FROM %s.sesiones_por_usuario WHERE usuario_id = %d LIMIT 50;', $keyspace, $userId)],
    'Q5' => ['m2', 'Amigos del perfil', 'usuarios_amigos_por_username',
        sprintf("SELECT JSON username, amigo_id, textAsBlob(amigo_username) AS amigo_username_hex, textAsBlob(email) AS email_hex, textAsBlob(comunidad) AS comunidad_hex, textAsBlob(bio) AS bio_hex, textAsBlob(cancion_perfil) AS cancion_perfil_hex FROM %s.usuarios_amigos_por_username WHERE username = '%s' LIMIT 50;", $keyspace, cqlString($username))],
    'Q6' => ['m2', 'Top de amigos', 'top_amigos_por_usuario',
        sprintf("SELECT JSON username, posicion, amigo_id, textAsBlob(amigo_username) AS amigo_username_hex FROM %s.top_amigos_por_usuario WHERE username = '%s' LIMIT 20;", $keyspace, cqlString($username))],
    'Q7' => ['m2', 'Usuarios bloqueados', 'bloqueados_por_usuario',
        sprintf("SELECT JSON username, bloqueado_usuario_id, fecha_bloqueo, textAsBlob(motivo) AS motivo_hex FROM %s.bloqueados_por_usuario WHERE username = '%s' LIMIT 50;", $keyspace, cqlString($username))],
    'Q8' => ['m2', 'Solicitudes recibidas', 'solicitudes_por_receptor',
        sprintf('SELECT JSON receptor_id, fecha_envio, solicitud_id, textAsBlob(estatus) AS estatus_hex, textAsBlob(emisor_username) AS emisor_username_hex FROM %s.solicitudes_por_receptor WHERE receptor_id = %d LIMIT 50;', $keyspace, $userId)],
    'Q9' => ['m2', 'Solicitudes enviadas', 'solicitudes_por_emisor',
        sprintf('SELECT JSON emisor_id, fecha_envio, solicitud_id, textAsBlob(estatus) AS estatus_hex, receptor_id, textAsBlob(receptor_username) AS receptor_username_hex FROM %s.solicitudes_por_emisor WHERE emisor_id = %d LIMIT 50;', $keyspace, $userId)],
    'Q10' => ['m3', 'Publicaciones del usuario', 'publicaciones_por_usuario',
        sprintf('SELECT JSON usuario_id, fecha_publicacion, post_id, textAsBlob(username) AS username_hex, textAsBlob(contenido) AS contenido_hex, textAsBlob(visibilidad) AS visibilidad_hex FROM %s.publicaciones_por_usuario WHERE usuario_id = %d LIMIT 50;', $keyspace, $userId)],
    'Q11' => ['m3', 'Reacciones de una publicación', 'reacciones_por_post',
        sprintf('SELECT JSON post_id, fecha_reaccion, reaccion_id, usuario_id, textAsBlob(username) AS username_hex, textAsBlob(nombre_reaccion) AS nombre_reaccion_hex, textAsBlob(icono_url) AS icono_url_hex FROM %s.reacciones_por_post WHERE post_id = %d LIMIT 50;', $keyspace, $queryParams['post_id'])],
    'Q12' => ['m3', 'Etiquetas de una publicación', 'etiquetado_por_publicacion',
        sprintf('SELECT JSON post_id, usuario_etiquetado_id, textAsBlob(username_etiquetado) AS username_etiquetado_hex FROM %s.etiquetado_por_publicacion WHERE post_id = %d LIMIT 50;', $keyspace, $queryParams['post_id'])],
    'Q13' => ['m3', 'Álbumes del usuario', 'albumes_por_usuario',
        sprintf('SELECT JSON usuario_id, fecha_creacion, album_id, textAsBlob(titulo) AS titulo_hex FROM %s.albumes_por_usuario WHERE usuario_id = %d LIMIT 50;', $keyspace, $userId)],
    'Q14' => ['m3', 'Fotos de un álbum', 'fotos_por_album',
        sprintf('SELECT JSON album_id, foto_id, textAsBlob(ruta_archivo) AS ruta_archivo_hex, textAsBlob(descripcion) AS descripcion_hex FROM %s.fotos_por_album WHERE album_id = %d LIMIT 100;', $keyspace, $queryParams['album_id'])],
    'Q15' => ['m3', 'Publicaciones donde me etiquetaron', 'publicaciones_por_etiquetado',
        sprintf('SELECT JSON usuario_etiquetado_id, fecha_publicacion, post_id, autor_id, textAsBlob(autor_username) AS autor_username_hex, textAsBlob(contenido) AS contenido_hex FROM %s.publicaciones_por_etiquetado WHERE usuario_etiquetado_id = %d LIMIT 50;', $keyspace, $userId)],
    'Q16' => ['m3', 'Reacciones del usuario', 'reacciones_por_usuario',
        sprintf('SELECT JSON usuario_id, fecha_reaccion, reaccion_id, textAsBlob(nombre_reaccion) AS nombre_reaccion_hex, textAsBlob(autor_post_username) AS autor_post_username_hex FROM %s.reacciones_por_usuario WHERE usuario_id = %d LIMIT 50;', $keyspace, $userId)],
    'Q17' => ['m3', 'Publicación por ID', 'posts_por_id',
        sprintf('SELECT JSON post_id, usuario_id, textAsBlob(username) AS username_hex, textAsBlob(contenido) AS contenido_hex, textAsBlob(visibilidad) AS visibilidad_hex, fecha_publicacion FROM %s.posts_por_id WHERE post_id = %d;', $keyspace, $queryParams['post_id'])],
    'Q18' => ['m4', 'Conversaciones del usuario', 'conversaciones_por_usuario',
        sprintf('SELECT JSON usuario_id, fecha_creacion, conversacion_id, textAsBlob(tipo) AS tipo_hex, textAsBlob(rol_chat) AS rol_chat_hex FROM %s.conversaciones_por_usuario WHERE usuario_id = %d LIMIT 50;', $keyspace, $userId)],
    'Q19' => ['m4', 'Mensajes de una conversación', 'mensajes_por_conversacion',
        sprintf('SELECT JSON conversacion_id, fecha_envio, mensaje_id, emisor_id, textAsBlob(emisor_username) AS emisor_username_hex, textAsBlob(contenido) AS contenido_hex, leido FROM %s.mensajes_por_conversacion WHERE conversacion_id = %d LIMIT 100;', $keyspace, $queryParams['conversation_id'])],
    'Q20' => ['m4', 'Participantes de una conversación', 'participantes_por_conversacion',
        sprintf('SELECT JSON conversacion_id, usuario_id, textAsBlob(username) AS username_hex, textAsBlob(rol_chat) AS rol_chat_hex FROM %s.participantes_por_conversacion WHERE conversacion_id = %d LIMIT 50;', $keyspace, $queryParams['conversation_id'])],
    'Q21' => ['m4', 'Notificaciones del usuario', 'notificacion_por_usuario',
        sprintf('SELECT JSON usuario_destino_id, fecha_alerta, notificacion_id, vista, textAsBlob(tipo_alerta) AS tipo_alerta_hex, referencia_id FROM %s.notificacion_por_usuario WHERE usuario_destino_id = %d LIMIT 50;', $keyspace, $userId)],
    'Q22' => ['m5', 'Grupos del usuario', 'grupos_por_usuario',
        sprintf('SELECT JSON usuario_id, grupo_id, textAsBlob(nombre_grupo) AS nombre_grupo_hex, textAsBlob(categoria) AS categoria_hex, textAsBlob(rol_miembro) AS rol_miembro_hex, fecha_union FROM %s.grupos_por_usuario WHERE usuario_id = %d LIMIT 50;', $keyspace, $userId)],
    'Q23' => ['m5', 'Grupos por categoría', 'grupos_por_categoria',
        sprintf("SELECT JSON textAsBlob(categoria) AS categoria_hex, grupo_id, textAsBlob(nombre) AS nombre_hex, textAsBlob(descripcion) AS descripcion_hex FROM %s.grupos_por_categoria WHERE categoria = '%s' LIMIT 50;", $keyspace, cqlString($queryParams['category']))],
    'Q24' => ['m5', 'Miembros de un grupo', 'miembros_por_grupo',
        sprintf('SELECT JSON grupo_id, usuario_id, textAsBlob(rol_miembro) AS rol_miembro_hex, textAsBlob(username) AS username_hex, fecha_union FROM %s.miembros_por_grupo WHERE grupo_id = %d LIMIT 100;', $keyspace, $queryParams['group_id'])],
    'Q25' => ['m5', 'Eventos de un grupo', 'eventos_por_grupo',
        sprintf('SELECT JSON grupo_id, fecha_evento, evento_id, textAsBlob(titulo) AS titulo_hex, textAsBlob(ubicacion) AS ubicacion_hex FROM %s.eventos_por_grupo WHERE grupo_id = %d LIMIT 50;', $keyspace, $queryParams['group_id'])],
    'Q26' => ['m5', 'Asistentes a un evento', 'asistentes_por_evento',
        sprintf('SELECT JSON evento_id, usuario_id, textAsBlob(estado_asistente) AS estado_asistente_hex, textAsBlob(username) AS username_hex FROM %s.asistentes_por_evento WHERE evento_id = %d LIMIT 100;', $keyspace, $queryParams['event_id'])],
    'Q27' => ['m5', 'Eventos del usuario', 'eventos_por_usuario',
        sprintf('SELECT JSON usuario_id, fecha_evento, evento_id, textAsBlob(estado_asistencia) AS estado_asistencia_hex, textAsBlob(titulo_evento) AS titulo_evento_hex, textAsBlob(ubicacion) AS ubicacion_hex, textAsBlob(nombre_grupo) AS nombre_grupo_hex FROM %s.eventos_por_usuario WHERE usuario_id = %d LIMIT 50;', $keyspace, $userId)],
    'Q28' => ['m5', 'Reportes por estado', 'reportes_por_estado',
        sprintf("SELECT JSON textAsBlob(estado_resolucion) AS estado_resolucion_hex, reporte_id, textAsBlob(tipo_objetivo) AS tipo_objetivo_hex, objetivo_id, reportante_id, textAsBlob(reportante_username) AS reportante_username_hex, textAsBlob(motivo) AS motivo_hex FROM %s.reportes_por_estado WHERE estado_resolucion = '%s' LIMIT 50;", $keyspace, cqlString($queryParams['report_status']))],
];

$moduleNames = [
    'm1' => 'Acceso, identidad y seguridad',
    'm2' => 'Relaciones sociales y privacidad',
    'm3' => 'Contenido, álbumes y reacciones',
    'm4' => 'Mensajería y notificaciones',
    'm5' => 'Comunidades, eventos y moderación',
];
$requestedQuery = strtoupper(trim((string) ($_GET['q'] ?? '')));
$queryResult = null;
$queryRows = [];
$queryError = null;

if ($requestedQuery !== '' && isset($queries[$requestedQuery])) {
    $queryResult = $queries[$requestedQuery];
    $rawResult = runCql($containerName, $queryResult[3], $queryError);
    if ($rawResult === null) {
        logCqlFailure($queryError);
    } else {
        foreach (parseCqlJsonRows($rawResult) as $row) {
            foreach (array_keys($row) as $column) {
                if (str_ends_with($column, '_hex')) {
                    $decodedColumn = substr($column, 0, -4);
                    $row[$decodedColumn] = decodeCqlText($row[$column]);
                    unset($row[$column]);
                }
            }
            $queryRows[] = $row;
        }
    }
}

$queriesByModule = [];
foreach ($queries as $queryId => $query) {
    $queriesByModule[$query[0]][$queryId] = $query;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Consultas Q1–Q28 · SpaceHey</title>
  <link rel="stylesheet" href="social.css">
  <link rel="stylesheet" href="query_lab.css">
</head>
<body>
  <header class="site-header">
    <div class="header-inner">
      <a class="brand" href="index.php" aria-label="SpaceHey, inicio">
        <span class="brand-mark">s</span><span>spacehey</span>
      </a>
      <nav class="main-nav" aria-label="Navegación principal">
        <a class="nav-link" href="index.php">Inicio</a>
        <a class="nav-link" href="index.php?page=modulos">Funciones sociales</a>
        <a class="nav-link active" href="index.php?page=consultas">Consultas Q1–Q28</a>
      </nav>
      <div class="account-menu">
        <span class="account-name">@<?= h($username) ?></span>
        <form method="post" action="index.php">
          <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
          <input type="hidden" name="action" value="logout">
          <button class="text-button" type="submit">Cerrar sesión</button>
        </form>
      </div>
    </div>
  </header>

  <?php if ($flash !== null): ?>
    <div class="flash <?= h($flashType) ?>" role="status"><?= h($flash['message'] ?? '') ?></div>
  <?php endif; ?>

  <main class="query-page">
    <header class="query-page-heading">
      <div>
        <span class="eyebrow">LABORATORIO CASSANDRA</span>
        <h1>Consultas de los cinco módulos</h1>
        <p>Ejecuta cada patrón de lectura del diagrama con tu cuenta. Las consultas son de solo lectura.</p>
      </div>
      <span class="connection-chip <?= $databaseOnline ? 'online' : 'offline' ?>"><i></i><?= $databaseOnline ? 'Cassandra conectada' : 'Sin conexión' ?></span>
    </header>

    <?php if ($requestedQuery !== '' && !isset($queries[$requestedQuery])): ?>
      <div class="inline-alert error">No reconozco esa consulta. Elige una de las opciones del diagrama.</div>
    <?php elseif ($queryError !== null): ?>
      <div class="inline-alert error">No se pudo ejecutar <?= h($requestedQuery) ?>. Revisa Cassandra y vuelve a intentar.</div>
    <?php elseif ($queryResult !== null): ?>
      <section class="query-result card">
        <div class="query-result-heading">
          <div><span class="query-id"><?= h($requestedQuery) ?></span><h2><?= h($queryResult[1]) ?></h2></div>
          <span class="result-count"><?= count($queryRows) ?> filas</span>
        </div>
        <p class="query-table-name"><?= h($queryResult[2]) ?></p>
        <code class="query-cql"><?= h($queryResult[3]) ?></code>
        <?php if ($queryRows === []): ?>
          <p class="empty-result">La consulta se ejecutó correctamente, pero todavía no hay filas para esa clave.</p>
        <?php else: ?>
          <div class="table-scroll">
            <table>
              <thead><tr><?php foreach (array_keys($queryRows[0]) as $column): ?><th><?= h($column) ?></th><?php endforeach; ?></tr></thead>
              <tbody><?php foreach ($queryRows as $row): ?><tr><?php foreach ($row as $value): ?><td><?= h($value) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <form class="query-params card" method="get" action="index.php">
      <input type="hidden" name="page" value="consultas">
      <div class="params-heading"><div><h2>Parámetros de consulta</h2><p>Se usan en las consultas que dependen de IDs o categorías.</p></div><button class="button primary" type="submit">Aplicar</button></div>
      <div class="params-grid">
        <label>Post ID<input type="number" name="post_id" min="0" value="<?= $queryParams['post_id'] ?>"></label>
        <label>Album ID<input type="number" name="album_id" min="0" value="<?= $queryParams['album_id'] ?>"></label>
        <label>Conversación ID<input type="number" name="conversation_id" min="0" value="<?= $queryParams['conversation_id'] ?>"></label>
        <label>Grupo ID<input type="number" name="group_id" min="0" value="<?= $queryParams['group_id'] ?>"></label>
        <label>Evento ID<input type="number" name="event_id" min="0" value="<?= $queryParams['event_id'] ?>"></label>
        <label>Comunidad<input type="text" name="community" maxlength="100" value="<?= h($queryParams['community']) ?>"></label>
        <label>Categoría<input type="text" name="category" maxlength="100" value="<?= h($queryParams['category']) ?>"></label>
        <label>Estado del reporte<input type="text" name="report_status" maxlength="50" value="<?= h($queryParams['report_status']) ?>"></label>
      </div>
    </form>

    <?php foreach ($queriesByModule as $moduleId => $moduleQueries): ?>
      <section class="query-module">
        <header><span><?= h(strtoupper($moduleId)) ?></span><h2><?= h($moduleNames[$moduleId]) ?></h2></header>
        <div class="query-grid">
          <?php foreach ($moduleQueries as $queryId => $query): ?>
            <article class="query-card <?= $requestedQuery === $queryId ? 'selected' : '' ?>">
              <div class="query-card-top"><span class="query-id"><?= h($queryId) ?></span><code><?= h($query[2]) ?></code></div>
              <h3><?= h($query[1]) ?></h3>
              <form method="get" action="index.php">
                <input type="hidden" name="page" value="consultas">
                <input type="hidden" name="q" value="<?= h($queryId) ?>">
                <?php foreach ($queryParams as $name => $value): ?>
                  <input type="hidden" name="<?= h($name) ?>" value="<?= h($value) ?>">
                <?php endforeach; ?>
                <button class="query-run" type="submit">Ejecutar consulta <span aria-hidden="true">→</span></button>
              </form>
            </article>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endforeach; ?>
    <p class="query-footnote">Q1–Q28 cubren los patrones del diagrama; las tablas sin datos muestran cero filas hasta que se carguen registros.</p>
  </main>
</body>
</html>
