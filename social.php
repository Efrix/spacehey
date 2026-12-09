<?php
declare(strict_types=1);

$sessionOptions = [
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
];
session_set_cookie_params($sessionOptions);
session_start();

$cassandraHost = getenv('CASSANDRA_HOST') ?: '127.0.0.1';
$cassandraPort = (int) (getenv('CASSANDRA_PORT') ?: 9042);
$containerName = getenv('CASSANDRA_CONTAINER') ?: 'cassandra-seed';
$keyspace = 'spacehey';

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function cqlString(string $value): string
{
    return str_replace("'", "''", $value);
}

function runCql(string $container, string $query, ?string &$error = null): ?string
{
    if (!function_exists('proc_open')) {
        $error = 'PHP no permite iniciar procesos desde el servidor web.';
        return null;
    }

    $docker = getenv('DOCKER_BIN') ?: 'docker';
    $process = proc_open(
        [$docker, 'exec', '-i', $container, 'cqlsh', '127.0.0.1', '9042', '-e', $query],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        $error = 'No se pudo iniciar Docker.';
        return null;
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    if ($exitCode !== 0) {
        $error = trim((string) $stdout . "\n" . (string) $stderr);
        return null;
    }

    return trim((string) $stdout . "\n" . (string) $stderr);
}

function parseCqlJsonRows(string $output): array
{
    $rows = [];

    foreach (preg_split('/\R/', $output) ?: [] as $line) {
        $line = trim($line);
        if (!str_starts_with($line, '{')) {
            continue;
        }

        $row = json_decode($line, true);
        if (is_array($row)) {
            $rows[] = $row;
        }
    }

    return $rows;
}

function decodeCqlText(mixed $hexValue): string
{
    if (!is_string($hexValue) || preg_match('/^0x(?:[a-f0-9]{2})*$/i', $hexValue) !== 1) {
        return '';
    }

    $decoded = hex2bin(substr($hexValue, 2));
    return $decoded === false ? '' : $decoded;
}

function applied(string $output): bool
{
    return preg_match('/^\s*true\s*$/mi', $output) === 1;
}

function setFlash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function redirectTo(string $location = 'index.php'): never
{
    header('Location: ' . $location, true, 303);
    exit;
}

function logCqlFailure(?string $error): void
{
    if ($error !== null && $error !== '') {
        error_log('[SpaceHey/Cassandra] ' . $error);
    }
}

function ensureDefaultCommunityMembership(string $container, string $keyspace, int $userId, string $username, ?string &$error): bool
{
    $community = 'SpaceHey';
    $userRows = runCql(
        $container,
        sprintf('SELECT JSON textAsBlob(comunidad) AS comunidad_hex FROM %s.comunidad_por_usuario WHERE usuario_id = %d LIMIT 50;', $keyspace, $userId),
        $error
    );
    if ($userRows === null) {
        return false;
    }

    $hasUserIndex = false;
    foreach (parseCqlJsonRows($userRows) as $row) {
        if (decodeCqlText($row['comunidad_hex'] ?? null) === $community) {
            $hasUserIndex = true;
            break;
        }
    }

    $communityRows = runCql(
        $container,
        sprintf("SELECT JSON usuario_id FROM %s.usuarios_por_comunidad WHERE comunidad = '%s' LIMIT 100;", $keyspace, cqlString($community)),
        $error
    );
    if ($communityRows === null) {
        return false;
    }

    $hasCommunityIndex = false;
    foreach (parseCqlJsonRows($communityRows) as $row) {
        if ((int) ($row['usuario_id'] ?? 0) === $userId) {
            $hasCommunityIndex = true;
            break;
        }
    }

    $statements = [];
    $registeredAt = gmdate('Y-m-d\TH:i:s\Z');
    if (!$hasUserIndex) {
        $statements[] = sprintf(
            "INSERT INTO %s.comunidad_por_usuario (usuario_id, comunidad, fecha_registro, username) VALUES (%d, '%s', '%s', '%s');",
            $keyspace,
            $userId,
            cqlString($community),
            $registeredAt,
            cqlString($username)
        );
    }
    if (!$hasCommunityIndex) {
        $ipAddress = cqlString((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $statements[] = sprintf(
            "INSERT INTO %s.usuarios_por_comunidad (comunidad, fecha_registro, usuario_id, username, ip_origen) VALUES ('%s', '%s', %d, '%s', '%s');",
            $keyspace,
            cqlString($community),
            $registeredAt,
            $userId,
            cqlString($username),
            $ipAddress
        );
    }

    if ($statements === []) {
        return true;
    }

    return runCql($container, implode("\n", $statements), $error) !== null;
}

function recordUserSession(string $container, string $keyspace, int $userId, string $username, ?string &$error): bool
{
    $sessionId = random_int(1, 2000000000);
    $ipAddress = cqlString((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    $nodeName = cqlString(gethostname() ?: 'web');
    $query = sprintf(
        "INSERT INTO %s.sesiones_por_usuario (usuario_id, fecha_inicio, sesion_id, ip_origen, nodo_conexion, username) VALUES (%d, toTimestamp(now()), %d, '%s', '%s', '%s');",
        $keyspace,
        $userId,
        $sessionId,
        $ipAddress,
        $nodeName,
        cqlString($username)
    );

    return runCql($container, $query, $error) !== null;
}

$csrfToken = $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
$user = is_array($_SESSION['user'] ?? null) ? $_SESSION['user'] : null;
$flash = is_array($_SESSION['flash'] ?? null) ? $_SESSION['flash'] : null;
unset($_SESSION['flash']);

$socket = @fsockopen($cassandraHost, $cassandraPort, $socketError, $socketErrorNumber, 1.5);
$databaseOnline = $socket !== false;
if ($socket !== false) {
    fclose($socket);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $submittedToken = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrfToken, $submittedToken)) {
        setFlash('error', 'La sesión del formulario venció. Inténtalo otra vez.');
        redirectTo();
    }

    $action = (string) ($_POST['action'] ?? '');
    $cqlError = null;

    if ($action === 'logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        setFlash('success', 'Cerraste sesión correctamente.');
        redirectTo();
    }

    if ($action === 'register') {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $username = strtolower(trim((string) ($_POST['username'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $passwordConfirmation = (string) ($_POST['password_confirmation'] ?? '');
        $bio = trim((string) ($_POST['bio'] ?? ''));
        $errors = [];

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Escribe un correo válido.';
        }
        if (strlen($email) > 254) {
            $errors[] = 'El correo es demasiado largo.';
        }
        if (preg_match('/^[a-z0-9._-]{3,24}$/', $username) !== 1) {
            $errors[] = 'El nombre de usuario debe tener 3–24 caracteres: letras, números, punto, guion o guion bajo.';
        }
        if (strlen($password) < 10) {
            $errors[] = 'La contraseña debe tener al menos 10 caracteres.';
        }
        if (!hash_equals($password, $passwordConfirmation)) {
            $errors[] = 'Las contraseñas no coinciden.';
        }
        if (strlen($bio) > 240) {
            $errors[] = 'La descripción permite hasta 240 caracteres.';
        }

        if ($errors !== []) {
            setFlash('error', implode(' ', $errors));
            redirectTo();
        }

        $userId = random_int(10000000, 2000000000);
        $usernameQuery = sprintf(
            "INSERT INTO %s.usuarios_por_username (username, usuario_id, email) VALUES ('%s', %d, '%s') IF NOT EXISTS;",
            $keyspace,
            cqlString($username),
            $userId,
            cqlString($email)
        );
        $usernameOutput = runCql($containerName, $usernameQuery, $cqlError);

        if ($usernameOutput === null) {
            logCqlFailure($cqlError);
            setFlash('error', 'No se pudo conectar con Cassandra. Revisa el servicio y vuelve a intentar.');
            redirectTo();
        }

        $createdUsername = applied($usernameOutput);
        if (!$createdUsername) {
            setFlash('error', 'Ese nombre de usuario ya está ocupado.');
            redirectTo();
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $userQuery = sprintf(
            "INSERT INTO %s.usuarios_por_email (email, usuario_id, password_hash, estado_cuenta, comunidad) VALUES ('%s', %d, '%s', 'ACTIVA', 'SpaceHey') IF NOT EXISTS;",
            $keyspace,
            cqlString($email),
            $userId,
            cqlString($passwordHash)
        );
        $userOutput = runCql($containerName, $userQuery, $cqlError);

        if ($userOutput === null || !applied($userOutput)) {
            $cleanupError = null;
            runCql(
                $containerName,
                sprintf("DELETE FROM %s.usuarios_por_username WHERE username = '%s';", $keyspace, cqlString($username)),
                $cleanupError
            );
            logCqlFailure($cqlError ?? 'El correo ya está registrado.');
            setFlash('error', 'No se pudo crear la cuenta. Comprueba si el correo ya está registrado e inténtalo de nuevo.');
            redirectTo();
        }

        $profileQuery = sprintf(
            "INSERT INTO %s.perfiles_por_usuario_id (usuario_id, username, bio, tema_css, cancion_perfil, fecha_registro) VALUES (%d, '%s', '%s', 'spacehey-blue', '', toTimestamp(now()));",
            $keyspace,
            $userId,
            cqlString($username),
            cqlString($bio)
        );
        if (runCql($containerName, $profileQuery, $cqlError) === null) {
            $cleanupError = null;
            runCql($containerName, sprintf("DELETE FROM %s.usuarios_por_email WHERE email = '%s';", $keyspace, cqlString($email)), $cleanupError);
            runCql($containerName, sprintf("DELETE FROM %s.usuarios_por_username WHERE username = '%s';", $keyspace, cqlString($username)), $cleanupError);
            logCqlFailure($cqlError);
            setFlash('error', 'La cuenta no se pudo terminar de crear. Inténtalo otra vez.');
            redirectTo();
        }

        session_regenerate_id(true);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['user'] = ['id' => $userId, 'email' => $email, 'username' => $username, 'bio' => $bio];
        $membershipSaved = ensureDefaultCommunityMembership($containerName, $keyspace, $userId, $username, $cqlError);
        $sessionSaved = recordUserSession($containerName, $keyspace, $userId, $username, $cqlError);
        if (!$membershipSaved || !$sessionSaved) {
            logCqlFailure($cqlError);
            setFlash('error', 'La cuenta se creó, pero no pudimos completar el registro de comunidad o sesión. Revisa el registro del servidor.');
        } else {
            setFlash('success', '¡Bienvenido a SpaceHey! Tu perfil ya está listo.');
        }
        redirectTo();
    }

    if ($action === 'login') {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || $password === '') {
            setFlash('error', 'Revisa el correo y la contraseña.');
            redirectTo();
        }

        $loginQuery = sprintf(
            "SELECT JSON usuario_id, password_hash, estado_cuenta FROM %s.usuarios_por_email WHERE email = '%s';",
            $keyspace,
            cqlString($email)
        );
        $loginOutput = runCql($containerName, $loginQuery, $cqlError);
        if ($loginOutput === null) {
            logCqlFailure($cqlError);
            setFlash('error', 'No se pudo conectar con Cassandra. Revisa el servicio y vuelve a intentar.');
            redirectTo();
        }

        $loginRows = parseCqlJsonRows($loginOutput);
        $account = $loginRows[0] ?? null;
        if (
            $account === null
            || strtolower((string) ($account['estado_cuenta'] ?? '')) !== 'activa'
            || !password_verify($password, (string) ($account['password_hash'] ?? ''))
        ) {
            setFlash('error', 'Correo o contraseña incorrectos.');
            redirectTo();
        }

        $userId = (int) ($account['usuario_id'] ?? 0);
        $profileQuery = sprintf(
            'SELECT JSON username, textAsBlob(bio) AS bio_hex FROM %s.perfiles_por_usuario_id WHERE usuario_id = %d;',
            $keyspace,
            $userId
        );
        $profileOutput = runCql($containerName, $profileQuery, $cqlError);
        if ($profileOutput === null) {
            logCqlFailure($cqlError);
            setFlash('error', 'No se pudo cargar tu perfil. Inténtalo de nuevo.');
            redirectTo();
        }

        $profile = parseCqlJsonRows($profileOutput)[0] ?? [];
        $profile['bio'] = decodeCqlText($profile['bio_hex'] ?? null);
        $username = (string) ($profile['username'] ?? strstr($email, '@', true));
        session_regenerate_id(true);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['user'] = [
            'id' => $userId,
            'email' => $email,
            'username' => $username,
            'bio' => (string) ($profile['bio'] ?? ''),
        ];
        $membershipSaved = ensureDefaultCommunityMembership($containerName, $keyspace, $userId, $username, $cqlError);
        $sessionSaved = recordUserSession($containerName, $keyspace, $userId, $username, $cqlError);
        if (!$membershipSaved || !$sessionSaved) {
            logCqlFailure($cqlError);
            setFlash('error', 'Iniciaste sesión, pero no pudimos completar el registro de comunidad o sesión. Revisa el registro del servidor.');
        } else {
            setFlash('success', 'Qué bueno verte de nuevo.');
        }
        redirectTo();
    }

    if ($action === 'create_post') {
        if ($user === null) {
            setFlash('error', 'Inicia sesión para publicar.');
            redirectTo();
        }

        $content = trim((string) ($_POST['content'] ?? ''));
        $visibility = (string) ($_POST['visibility'] ?? 'publica');
        $length = function_exists('mb_strlen') ? mb_strlen($content, 'UTF-8') : strlen($content);

        if ($content === '' || $length > 500) {
            setFlash('error', 'Escribe una publicación de hasta 500 caracteres.');
            redirectTo();
        }
        if (!in_array($visibility, ['publica', 'privada'], true)) {
            setFlash('error', 'Selecciona una visibilidad válida.');
            redirectTo();
        }

        $userId = (int) $user['id'];
        $postId = random_int(1, 2000000000);
        $publishedAt = gmdate('Y-m-d\TH:i:s\Z');
        $postQuery = sprintf(
            "INSERT INTO %s.posts_por_id (post_id, usuario_id, username, contenido, visibilidad, fecha_publicacion) VALUES (%d, %d, '%s', '%s', '%s', '%s') IF NOT EXISTS;",
            $keyspace,
            $postId,
            $userId,
            cqlString((string) $user['username']),
            cqlString($content),
            cqlString($visibility),
            $publishedAt
        );
        $postOutput = runCql($containerName, $postQuery, $cqlError);

        if ($postOutput === null || !applied($postOutput)) {
            logCqlFailure($cqlError ?? 'Colisión al reservar el identificador de publicación.');
            setFlash('error', 'No se pudo publicar en este momento. Tu texto no se guardó; vuelve a intentar.');
            redirectTo();
        }

        $timelineQuery = sprintf(
            "INSERT INTO %s.publicaciones_por_usuario (usuario_id, fecha_publicacion, post_id, username, contenido, visibilidad) VALUES (%d, '%s', %d, '%s', '%s', '%s');",
            $keyspace,
            $userId,
            $publishedAt,
            $postId,
            cqlString((string) $user['username']),
            cqlString($content),
            cqlString($visibility)
        );
        if (runCql($containerName, $timelineQuery, $cqlError) === null) {
            logCqlFailure($cqlError);
            setFlash('error', 'La publicación se guardó, pero no se pudo actualizar tu muro. Recarga en un momento.');
            redirectTo();
        }

        if ($visibility === 'publica') {
            $day = gmdate('Y-m-d', strtotime($publishedAt));
            $publicQuery = sprintf(
                "INSERT INTO %s.publicaciones_publicas_por_dia (dia, fecha_publicacion, post_id, usuario_id, username, contenido) VALUES ('%s', '%s', %d, %d, '%s', '%s');",
                $keyspace,
                $day,
                $publishedAt,
                $postId,
                $userId,
                cqlString((string) $user['username']),
                cqlString($content)
            );
            if (runCql($containerName, $publicQuery, $cqlError) === null) {
                logCqlFailure($cqlError);
                setFlash('error', 'Tu publicación está guardada en tu muro, pero no pudo aparecer en el inicio público.');
                redirectTo();
            }
        }

        setFlash('success', 'Tu publicación ya está en tu muro.');
        redirectTo('#feed');
    }

    if ($action === 'module_action') {
        require __DIR__ . '/social_modules.php';
        exit;
    }

    setFlash('error', 'No reconocí esa acción. Actualiza la página e inténtalo de nuevo.');
    redirectTo();
}

if ($user !== null && ($_GET['page'] ?? '') === 'modulos') {
    $username = (string) $user['username'];
    $initial = strtoupper(substr($username, 0, 1));
    $flashType = in_array($flash['type'] ?? '', ['success', 'error'], true) ? $flash['type'] : 'success';
    require __DIR__ . '/social_modules.php';
    exit;
}

if ($user !== null && ($_GET['page'] ?? '') === 'consultas') {
    $username = (string) $user['username'];
    $initial = strtoupper(substr($username, 0, 1));
    $flashType = in_array($flash['type'] ?? '', ['success', 'error'], true) ? $flash['type'] : 'success';
    require __DIR__ . '/query_lab.php';
    exit;
}

$posts = [];
$ownPostCount = 0;
$feedError = null;
$profileError = null;

if ($user !== null) {
    $userId = (int) $user['id'];
    $ownPostsQuery = sprintf(
        'SELECT JSON post_id, fecha_publicacion, username, textAsBlob(contenido) AS contenido_hex, visibilidad FROM %s.publicaciones_por_usuario WHERE usuario_id = %d LIMIT 50;',
        $keyspace,
        $userId
    );
    $ownPostsOutput = runCql($containerName, $ownPostsQuery, $feedError);
    $ownPosts = [];
    if ($ownPostsOutput !== null) {
        $ownPosts = parseCqlJsonRows($ownPostsOutput);
        foreach ($ownPosts as &$post) {
            $post['contenido'] = decodeCqlText($post['contenido_hex'] ?? null);
        }
        unset($post);
        $ownPostCount = count($ownPosts);
    } else {
        logCqlFailure($feedError);
    }

    $publicQueries = [];
    $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
    for ($dayOffset = 0; $dayOffset < 7; $dayOffset++) {
        $day = $today->modify('-' . $dayOffset . ' days')->format('Y-m-d');
        $publicQueries[] = sprintf(
            'SELECT JSON post_id, fecha_publicacion, usuario_id, username, textAsBlob(contenido) AS contenido_hex FROM %s.publicaciones_publicas_por_dia WHERE dia = \'%s\' LIMIT 100;',
            $keyspace,
            $day
        );
    }

    $publicFeedError = null;
    $publicOutput = runCql($containerName, implode("\n", $publicQueries), $publicFeedError);
    if ($publicOutput === null) {
        $feedError = $publicFeedError;
        logCqlFailure($publicFeedError);
    } else {
        $postsById = [];
        foreach (parseCqlJsonRows($publicOutput) as $post) {
            $post['contenido'] = decodeCqlText($post['contenido_hex'] ?? null);
            $post['visibilidad'] = 'publica';
            $postsById[(string) ($post['post_id'] ?? '')] = $post;
        }
        foreach ($ownPosts as $post) {
            $postsById[(string) ($post['post_id'] ?? '')] = $post;
        }

        $posts = array_values($postsById);
        usort($posts, static function (array $left, array $right): int {
            return (strtotime((string) ($right['fecha_publicacion'] ?? '')) ?: 0)
                <=> (strtotime((string) ($left['fecha_publicacion'] ?? '')) ?: 0);
        });
        $posts = array_slice($posts, 0, 50);
    }

    $profileQuery = sprintf(
        'SELECT JSON username, textAsBlob(bio) AS bio_hex FROM %s.perfiles_por_usuario_id WHERE usuario_id = %d;',
        $keyspace,
        $userId
    );
    $profileOutput = runCql($containerName, $profileQuery, $profileError);
    if ($profileOutput !== null) {
        $profile = parseCqlJsonRows($profileOutput)[0] ?? [];
        $profile['bio'] = decodeCqlText($profile['bio_hex'] ?? null);
        $user['username'] = (string) ($profile['username'] ?? $user['username']);
        $user['bio'] = (string) ($profile['bio'] ?? $user['bio']);
        $_SESSION['user'] = $user;
    } else {
        logCqlFailure($profileError);
    }
}

$username = $user !== null ? (string) $user['username'] : '';
$initial = $username !== '' ? strtoupper(substr($username, 0, 1)) : 'S';
$flashType = in_array($flash['type'] ?? '', ['success', 'error'], true) ? $flash['type'] : 'success';
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#2456a6">
  <title><?= $user !== null ? 'Inicio · ' . h($username) : 'Únete a SpaceHey' ?></title>
  <link rel="stylesheet" href="social.css">
  <?php if ($user !== null): ?><link rel="stylesheet" href="modules.css"><?php endif; ?>
</head>
<body>
  <header class="site-header">
    <div class="header-inner">
      <a class="brand" href="index.php" aria-label="SpaceHey, inicio">
        <span class="brand-mark">s</span><span>spacehey</span>
      </a>
      <?php if ($user !== null): ?>
        <nav class="main-nav" aria-label="Navegación principal">
          <a class="nav-link active" href="#feed"><span aria-hidden="true">⌂</span> Inicio</a>
          <a class="nav-link" href="#profile"><span aria-hidden="true">☺</span> Mi perfil</a>
          <a class="nav-link" href="index.php?page=modulos">Funciones sociales</a>
          <a class="nav-link" href="index.php?page=consultas">Módulos Q1–Q28</a>
        </nav>
        <div class="account-menu">
          <span class="account-name">@<?= h($username) ?></span>
          <form method="post" action="index.php">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
            <input type="hidden" name="action" value="logout">
            <button class="text-button" type="submit">Cerrar sesión</button>
          </form>
        </div>
      <?php else: ?>
        <a class="header-login" href="#login">Iniciar sesión</a>
      <?php endif; ?>
    </div>
  </header>

  <?php if ($flash !== null): ?>
    <div class="flash <?= h($flashType) ?>" role="status"><?= h($flash['message'] ?? '') ?></div>
  <?php endif; ?>

  <?php if ($user === null): ?>
    <main class="auth-layout">
      <section class="welcome-panel">
        <span class="eyebrow">TU ESPACIO, A TU MANERA</span>
        <h1>Vuelve a conectar<br>con tu gente.</h1>
        <p>Comparte lo que te gusta, crea tu perfil y encuentra tu comunidad. Un espacio para ser tú, sin complicaciones.</p>
        <div class="welcome-art" aria-hidden="true">
          <span class="art-star star-one">✦</span>
          <span class="art-star star-two">✧</span>
          <div class="art-card"><span class="art-avatar">s</span><span class="art-lines"><i></i><i></i><i></i></span><span class="art-heart">♥</span></div>
          <span class="art-dot dot-one"></span><span class="art-dot dot-two"></span><span class="art-dot dot-three"></span>
        </div>
        <p class="welcome-foot">Un perfil. Tus ideas. Tu comunidad.</p>
      </section>

      <section class="auth-panel" aria-label="Acceso a tu cuenta">
        <div class="auth-heading">
          <span class="eyebrow">EMPIEZA AQUÍ</span>
          <h2>Tu comunidad te espera</h2>
          <p>Entra a tu cuenta o crea una nueva.</p>
        </div>
        <?php if (!$databaseOnline): ?>
          <div class="inline-alert error">El servicio de datos no está disponible. Vuelve a intentarlo cuando Cassandra esté en línea.</div>
        <?php endif; ?>
        <form class="auth-form" id="login" method="post" action="index.php">
          <h3>Iniciar sesión</h3>
          <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
          <input type="hidden" name="action" value="login">
          <label for="login-email">Correo electrónico</label>
          <input id="login-email" type="email" name="email" autocomplete="email" maxlength="254" required>
          <label for="login-password">Contraseña</label>
          <input id="login-password" type="password" name="password" autocomplete="current-password" required>
          <button class="button primary full" type="submit" <?= !$databaseOnline ? 'disabled' : '' ?>>Entrar a mi cuenta</button>
        </form>
        <div class="form-divider"><span>o crea tu espacio</span></div>
        <form class="auth-form register-form" id="register" method="post" action="index.php">
          <h3>Crear cuenta</h3>
          <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
          <input type="hidden" name="action" value="register">
          <label for="register-username">Nombre de usuario</label>
          <div class="input-prefix"><span>@</span><input id="register-username" type="text" name="username" minlength="3" maxlength="24" pattern="[a-zA-Z0-9._\-]{3,24}" autocomplete="username" required></div>
          <label for="register-email">Correo electrónico</label>
          <input id="register-email" type="email" name="email" maxlength="254" autocomplete="email" required>
          <label for="register-bio">Una frase sobre ti <span class="optional">(opcional)</span></label>
          <input id="register-bio" type="text" name="bio" maxlength="240" placeholder="Me gusta la música, el diseño...">
          <div class="form-row">
            <div><label for="register-password">Contraseña</label><input id="register-password" type="password" name="password" minlength="10" autocomplete="new-password" required></div>
            <div><label for="register-confirm">Confirmar</label><input id="register-confirm" type="password" name="password_confirmation" minlength="10" autocomplete="new-password" required></div>
          </div>
          <p class="form-hint">Usa al menos 10 caracteres. Tu contraseña se guarda protegida.</p>
          <button class="button secondary full" type="submit" <?= !$databaseOnline ? 'disabled' : '' ?>>Crear mi cuenta</button>
        </form>
      </section>
    </main>
    <footer class="site-footer">SpaceHey · Un lugar para expresarte</footer>
  <?php else: ?>
    <main class="social-layout">
      <aside class="left-column">
        <section class="profile-card" id="profile">
          <div class="cover-art"><span>✦</span><span>✧</span></div>
          <div class="profile-details">
            <div class="avatar large"><?= h($initial) ?></div>
            <h1><?= h($username) ?></h1>
            <p class="handle">@<?= h($username) ?></p>
            <p class="bio"><?= h($user['bio'] !== '' ? $user['bio'] : 'Este espacio es tuyo. Cuéntale algo a tu comunidad.') ?></p>
            <div class="profile-stats"><span><strong><?= $ownPostCount ?></strong> publicaciones propias</span></div>
          </div>
          <a class="profile-action" href="#composer">Escribir una publicación <span>→</span></a>
        </section>
        <section class="side-card">
          <h2>Tu cuenta</h2>
          <p class="account-email"><?= h($user['email']) ?></p>
          <span class="private-note"><span class="status-dot"></span> Cuenta activa</span>
        </section>
      </aside>

      <section class="feed-column" id="feed">
        <div class="feed-heading">
          <div><span class="eyebrow">TU ESPACIO SOCIAL</span><h2>Inicio</h2></div>
          <span class="connection-chip <?= $databaseOnline ? 'online' : 'offline' ?>"><i></i><?= $databaseOnline ? 'Conectado' : 'Sin conexión' ?></span>
        </div>

        <?php if (!$databaseOnline): ?>
          <div class="inline-alert error">No hay conexión con Cassandra; publicar y cargar el muro no está disponible temporalmente.</div>
        <?php endif; ?>

        <section class="composer card">
          <div class="composer-top">
            <div class="avatar"><?= h($initial) ?></div>
            <div><strong>Hola, <?= h($username) ?></strong><span>¿Qué te gustaría compartir?</span></div>
          </div>
          <form method="post" action="index.php#feed">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
            <input type="hidden" name="action" value="create_post">
            <label class="sr-only" for="post-content">Escribe una publicación</label>
            <textarea id="post-content" name="content" maxlength="500" rows="4" placeholder="Comparte una idea, una canción o algo de tu día..." required <?= !$databaseOnline ? 'disabled' : '' ?>></textarea>
            <div class="composer-footer">
              <label class="visibility-label" for="post-visibility"><span aria-hidden="true">◉</span> Quién puede verla</label>
              <select id="post-visibility" name="visibility" <?= !$databaseOnline ? 'disabled' : '' ?>>
                <option value="publica">Pública</option>
                <option value="privada">Solo yo</option>
              </select>
              <button class="button primary" type="submit" <?= !$databaseOnline ? 'disabled' : '' ?>>Publicar <span aria-hidden="true">↗</span></button>
            </div>
          </form>
        </section>

        <div class="timeline-title"><h2>Publicaciones recientes</h2><span>Últimos 7 días</span></div>

        <?php if ($feedError !== null): ?>
          <div class="inline-alert error">No pudimos cargar tus publicaciones. Recarga la página para volver a intentarlo.</div>
        <?php elseif ($posts === []): ?>
          <section class="empty-state card">
            <div class="empty-icon" aria-hidden="true">✦</div>
            <h3>El inicio está tranquilo</h3>
            <p>Las publicaciones públicas de la comunidad aparecerán aquí. Comparte la primera.</p>
            <a class="button primary" href="#composer">Escribir publicación</a>
          </section>
        <?php else: ?>
          <?php foreach ($posts as $post): ?>
            <?php
              $postUsername = (string) ($post['username'] ?? $username);
              $postDate = strtotime((string) ($post['fecha_publicacion'] ?? ''));
              $postVisibility = (string) ($post['visibilidad'] ?? 'publica');
              $visibilityLabel = ['publica' => 'Pública', 'privada' => 'Solo yo', 'amigos' => 'Amigos'][$postVisibility] ?? 'Pública';
              $postIsMine = (int) ($post['usuario_id'] ?? $userId) === $userId;
            ?>
            <article class="post-card card">
              <header class="post-header">
                <div class="avatar"><?= h(strtoupper(substr($postUsername, 0, 1))) ?></div>
                <div class="post-author"><strong><?= h($postUsername) ?></strong><span>@<?= h($postUsername) ?></span></div>
                <div class="post-meta">
                  <time><?= $postDate === false ? 'Hace un momento' : h(date('d M · H:i', $postDate)) ?></time>
                  <span class="visibility-tag"><?= h($visibilityLabel) ?></span>
                </div>
              </header>
              <div class="post-content"><?= nl2br(h($post['contenido'] ?? '')) ?></div>
              <footer class="post-footer"><span><?= $postIsMine ? 'Tu publicación' : 'De la comunidad' ?></span><span>№ <?= h($post['post_id'] ?? '') ?></span></footer>
              <?php if ($postVisibility === 'publica' || $postIsMine): ?>
                <div class="post-reactions" aria-label="Reaccionar a la publicación">
                  <?php foreach (['Me gusta' => '♥', 'Me encanta' => '❤', 'Apoyo' => '✦'] as $reaction => $icon): ?>
                    <form method="post" action="index.php#feed">
                      <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                      <input type="hidden" name="action" value="module_action">
                      <input type="hidden" name="module_action" value="react_post">
                      <input type="hidden" name="post_id" value="<?= h($post['post_id'] ?? '') ?>">
                      <input type="hidden" name="return_to" value="feed">
                      <button type="submit" name="reaction" value="<?= h($reaction) ?>" aria-label="<?= h($reaction) ?>"><?= h($icon) ?> <?= h($reaction) ?></button>
                    </form>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>

      <aside class="right-column">
        <section class="side-card welcome-card">
          <div class="welcome-icon">✦</div>
          <h2>Tu lugar en SpaceHey</h2>
          <p>Tu cuenta y publicaciones se guardan en Cassandra. Vuelve cuando quieras: tu muro seguirá aquí.</p>
        </section>
        <section class="side-card service-card">
          <div class="service-heading"><span class="status-dot <?= $databaseOnline ? '' : 'down' ?>"></span><h2>Estado del servicio</h2></div>
          <p><?= $databaseOnline ? 'Todo listo para publicar.' : 'No podemos conectar ahora.' ?></p>
          <span class="service-address"><?= h($cassandraHost . ':' . $cassandraPort) ?></span>
        </section>
        <section class="side-card privacy-card">
          <h2>Tu privacidad importa</h2>
          <p>Las publicaciones públicas aparecen en el inicio. Las que marcas como privadas solo se muestran en tu propio muro.</p>
        </section>
      </aside>
    </main>
    <footer class="site-footer">SpaceHey · Tu espacio, a tu manera</footer>
  <?php endif; ?>
</body>
</html>
