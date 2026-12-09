CREATE KEYSPACE IF NOT EXISTS spacehey
WITH replication = {
  'class': 'SimpleStrategy',
  'replication_factor': 1
};

USE spacehey;

-- ==========================================
-- MODULO 1: Acceso, identidad y seguridad
-- ==========================================
CREATE TABLE IF NOT EXISTS usuarios_por_email (
  email text PRIMARY KEY,
  usuario_id int,
  password_hash text,
  estado_cuenta text,
  comunidad text
);

CREATE TABLE IF NOT EXISTS usuarios_por_username (
  username text PRIMARY KEY,
  usuario_id int,
  email text
);

CREATE TABLE IF NOT EXISTS perfiles_por_usuario_id (
  usuario_id int PRIMARY KEY,
  username text,
  bio text,
  tema_css text,
  cancion_perfil text,
  fecha_registro timestamp
);

CREATE TABLE IF NOT EXISTS comunidad_por_usuario (
  usuario_id int,
  comunidad text,
  fecha_registro timestamp,
  username text,
  PRIMARY KEY ((usuario_id), comunidad, fecha_registro)
);

CREATE TABLE IF NOT EXISTS usuarios_por_comunidad (
  comunidad text,
  fecha_registro timestamp,
  usuario_id int,
  username text,
  ip_origen text,
  PRIMARY KEY ((comunidad), fecha_registro, usuario_id)
) WITH CLUSTERING ORDER BY (fecha_registro DESC, usuario_id ASC);

CREATE TABLE IF NOT EXISTS sesiones_por_usuario (
  usuario_id int,
  fecha_inicio timestamp,
  sesion_id int,
  ip_origen text,
  nodo_conexion text,
  username text,
  PRIMARY KEY ((usuario_id), fecha_inicio, sesion_id)
) WITH CLUSTERING ORDER BY (fecha_inicio DESC, sesion_id DESC);

-- ==========================================
-- MODULO 2: Relaciones sociales y privacidad
-- ==========================================
CREATE TABLE IF NOT EXISTS usuarios_amigos_por_username (
  username text,
  amigo_id int,
  amigo_username text,
  email text,
  comunidad text,
  bio text,
  cancion_perfil text,
  PRIMARY KEY ((username), amigo_id)
);

CREATE TABLE IF NOT EXISTS top_amigos_por_usuario (
  username text,
  posicion tinyint,
  amigo_id int,
  amigo_username text,
  PRIMARY KEY ((username), posicion, amigo_id)
) WITH CLUSTERING ORDER BY (posicion ASC, amigo_id ASC);

CREATE TABLE IF NOT EXISTS bloqueados_por_usuario (
  username text,
  bloqueado_usuario_id int,
  fecha_bloqueo timestamp,
  motivo text,
  PRIMARY KEY ((username), bloqueado_usuario_id)
);

CREATE TABLE IF NOT EXISTS solicitudes_por_receptor (
  receptor_id int,
  fecha_envio timestamp,
  solicitud_id int,
  estatus text,
  emisor_username text,
  PRIMARY KEY ((receptor_id), fecha_envio, solicitud_id)
) WITH CLUSTERING ORDER BY (fecha_envio DESC, solicitud_id DESC);

CREATE TABLE IF NOT EXISTS solicitudes_por_emisor (
  emisor_id int,
  fecha_envio timestamp,
  solicitud_id int,
  estatus text,
  receptor_id int,
  receptor_username text,
  PRIMARY KEY ((emisor_id), fecha_envio, solicitud_id)
) WITH CLUSTERING ORDER BY (fecha_envio DESC, solicitud_id DESC);

-- ==========================================
-- MODULO 3: Contenido, albumes y reacciones
-- ==========================================
CREATE TABLE IF NOT EXISTS publicaciones_por_usuario (
  usuario_id int,
  fecha_publicacion timestamp,
  post_id int,
  username text,
  contenido text,
  visibilidad text,
  PRIMARY KEY ((usuario_id), fecha_publicacion, post_id)
) WITH CLUSTERING ORDER BY (fecha_publicacion DESC, post_id DESC);

CREATE TABLE IF NOT EXISTS publicaciones_publicas_por_dia (
  dia date,
  fecha_publicacion timestamp,
  post_id int,
  usuario_id int,
  username text,
  contenido text,
  PRIMARY KEY ((dia), fecha_publicacion, post_id)
) WITH CLUSTERING ORDER BY (fecha_publicacion DESC, post_id DESC);

CREATE TABLE IF NOT EXISTS reacciones_por_post (
  post_id int,
  fecha_reaccion timestamp,
  reaccion_id int,
  usuario_id int,
  username text,
  nombre_reaccion text,
  icono_url text,
  PRIMARY KEY ((post_id), fecha_reaccion, reaccion_id)
) WITH CLUSTERING ORDER BY (fecha_reaccion DESC, reaccion_id DESC);

CREATE TABLE IF NOT EXISTS etiquetado_por_publicacion (
  post_id int,
  usuario_etiquetado_id int,
  username_etiquetado text,
  PRIMARY KEY ((post_id), usuario_etiquetado_id)
);

CREATE TABLE IF NOT EXISTS albumes_por_usuario (
  usuario_id int,
  fecha_creacion date,
  album_id int,
  titulo text,
  PRIMARY KEY ((usuario_id), fecha_creacion, album_id)
) WITH CLUSTERING ORDER BY (fecha_creacion DESC, album_id DESC);

CREATE TABLE IF NOT EXISTS fotos_por_album (
  album_id int,
  foto_id int,
  ruta_archivo text,
  descripcion text,
  PRIMARY KEY ((album_id), foto_id)
);

CREATE TABLE IF NOT EXISTS publicaciones_por_etiquetado (
  usuario_etiquetado_id int,
  fecha_publicacion timestamp,
  post_id int,
  autor_id int,
  autor_username text,
  contenido text,
  PRIMARY KEY ((usuario_etiquetado_id), fecha_publicacion, post_id)
) WITH CLUSTERING ORDER BY (fecha_publicacion DESC, post_id DESC);

CREATE TABLE IF NOT EXISTS reacciones_por_usuario (
  usuario_id int,
  fecha_reaccion timestamp,
  reaccion_id int,
  nombre_reaccion text,
  autor_post_username text,
  PRIMARY KEY ((usuario_id), fecha_reaccion, reaccion_id)
) WITH CLUSTERING ORDER BY (fecha_reaccion DESC, reaccion_id DESC);

CREATE TABLE IF NOT EXISTS posts_por_id (
  post_id int PRIMARY KEY,
  usuario_id int,
  username text,
  contenido text,
  visibilidad text,
  fecha_publicacion timestamp
);

-- ==========================================
-- MODULO 4: Mensajeria y notificaciones
-- ==========================================
CREATE TABLE IF NOT EXISTS conversaciones_por_usuario (
  usuario_id int,
  fecha_creacion timestamp,
  conversacion_id int,
  tipo text,
  rol_chat text,
  PRIMARY KEY ((usuario_id), fecha_creacion, conversacion_id)
) WITH CLUSTERING ORDER BY (fecha_creacion DESC, conversacion_id DESC);

CREATE TABLE IF NOT EXISTS mensajes_por_conversacion (
  conversacion_id int,
  fecha_envio timestamp,
  mensaje_id int,
  emisor_id int,
  emisor_username text,
  contenido text,
  leido boolean,
  PRIMARY KEY ((conversacion_id), fecha_envio, mensaje_id)
) WITH CLUSTERING ORDER BY (fecha_envio ASC, mensaje_id ASC);

CREATE TABLE IF NOT EXISTS participantes_por_conversacion (
  conversacion_id int,
  usuario_id int,
  username text,
  rol_chat text,
  PRIMARY KEY ((conversacion_id), usuario_id)
);

CREATE TABLE IF NOT EXISTS notificacion_por_usuario (
  usuario_destino_id int,
  fecha_alerta timestamp,
  notificacion_id int,
  vista boolean,
  tipo_alerta text,
  referencia_id int,
  PRIMARY KEY ((usuario_destino_id), fecha_alerta, notificacion_id)
) WITH CLUSTERING ORDER BY (fecha_alerta DESC, notificacion_id DESC);

-- ==========================================
-- MODULO 5: Comunidades, eventos y moderacion
-- ==========================================
CREATE TABLE IF NOT EXISTS grupos_por_usuario (
  usuario_id int,
  grupo_id int,
  nombre_grupo text,
  categoria text,
  rol_miembro text,
  fecha_union date,
  PRIMARY KEY ((usuario_id), grupo_id)
);

CREATE TABLE IF NOT EXISTS grupos_por_categoria (
  categoria text,
  grupo_id int,
  nombre text,
  descripcion text,
  PRIMARY KEY ((categoria), grupo_id)
);

CREATE TABLE IF NOT EXISTS miembros_por_grupo (
  grupo_id int,
  usuario_id int,
  rol_miembro text,
  username text,
  fecha_union date,
  PRIMARY KEY ((grupo_id), usuario_id)
);

CREATE TABLE IF NOT EXISTS eventos_por_grupo (
  grupo_id int,
  fecha_evento timestamp,
  evento_id int,
  titulo text,
  ubicacion text,
  PRIMARY KEY ((grupo_id), fecha_evento, evento_id)
) WITH CLUSTERING ORDER BY (fecha_evento ASC, evento_id ASC);

CREATE TABLE IF NOT EXISTS asistentes_por_evento (
  evento_id int,
  usuario_id int,
  estado_asistente text,
  username text,
  PRIMARY KEY ((evento_id), usuario_id)
);

CREATE TABLE IF NOT EXISTS eventos_por_usuario (
  usuario_id int,
  fecha_evento timestamp,
  evento_id int,
  estado_asistencia text,
  titulo_evento text,
  ubicacion text,
  nombre_grupo text,
  PRIMARY KEY ((usuario_id), fecha_evento, evento_id)
) WITH CLUSTERING ORDER BY (fecha_evento ASC, evento_id ASC);

CREATE TABLE IF NOT EXISTS reportes_por_estado (
  estado_resolucion text,
  reporte_id int,
  tipo_objetivo text,
  objetivo_id int,
  reportante_id int,
  reportante_username text,
  motivo text,
  PRIMARY KEY ((estado_resolucion), reporte_id)
) WITH CLUSTERING ORDER BY (reporte_id DESC);