# SpaceHey

Aplicación PHP servida por Apache/XAMPP y conectada a Cassandra mediante Docker.
Incluye un nodo seed, un Compose opcional para agregar nodos y el esquema
Cassandra en `schema_5_modulos.cql/schema_5_modulos.cql`.

## Requisitos

- Windows con XAMPP (Apache y PHP).
- Docker Desktop con Docker Compose v2.
- El comando `docker` disponible para el proceso de Apache; PHP debe permitir
  `proc_open`.

## Ejecutar en XAMPP

1. Coloca el proyecto en `C:\xampp\htdocs\spacehey`.
2. Si aún no tienes un `.env`, crea uno desde la plantilla:

   ```powershell
   Copy-Item .env.example .env
   ```

   En `.env`, configura `SEED_IP` con una dirección IPv4 estable de este equipo
   que Cassandra pueda anunciar. No reemplaces tu `.env` local si ya está
   configurado.
3. Inicia Cassandra:

   ```powershell
   docker compose up -d
   ```

4. Crea el esquema (la primera vez, o cuando necesites aplicarlo):

   ```powershell
   docker exec cassandra-seed cqlsh -f /docker-entrypoint-initdb.d/schema_5_modulos.cql
   ```

5. Inicia Apache desde XAMPP y abre <http://localhost/spacehey/>.

La aplicación espera por defecto Cassandra en `127.0.0.1:9042` y el contenedor
`cassandra-seed`. Si cambias esos valores, configura `CASSANDRA_HOST`,
`CASSANDRA_PORT` y `CASSANDRA_CONTAINER` en el entorno de Apache y reinícialo.
El proceso de Apache también necesita poder ejecutar `docker`.

`docker compose down` detiene Cassandra sin borrar sus datos. Evita
`docker compose down -v` salvo que quieras eliminar permanentemente el volumen.
No publiques los puertos de Cassandra en Internet; limita el acceso con el
firewall a una red privada.

## Agregar un nodo Cassandra

Usa `docker-compose-nodo.yml` en otro equipo de la misma red privada que la
seed. En ese equipo, copia `.env.example` como `.env` y establece:

- `SEED_IP`: dirección de la seed que puede alcanzar este nodo.
- `NODE_IP`: dirección estable y única de este nodo.

No uses `localhost`, `127.0.0.1` ni la IP efímera del contenedor. Permite los
puertos TCP `7000` y `9042` solo entre los equipos del clúster. Luego ejecuta:

```powershell
docker compose -f docker-compose-nodo.yml config
docker compose -f docker-compose-nodo.yml up -d
docker exec cassandra-nodo-extra nodetool status
```

El nodo debe aparecer como `UN` (Up/Normal). El esquema se crea en la seed, no
en este Compose. Unir nodos no cambia automáticamente el factor de replicación
del keyspace; revisa la política de replicación antes de usar datos importantes.

Si ejecutas la aplicación web en el mismo equipo que este nodo, configura el
entorno de Apache con `CASSANDRA_HOST` igual a `NODE_IP`,
`CASSANDRA_PORT=9042` y `CASSANDRA_CONTAINER=cassandra-nodo-extra`.

## Archivos locales

`.env`, fotos de `uploads/`, `posts.json`, notas locales y la copia antigua
`para otros/` se conservan en tu equipo, pero se excluyen del repositorio. La
plantilla `.env.example` no contiene las direcciones de tu red.
