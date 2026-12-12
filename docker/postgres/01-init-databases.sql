-- Dev-only init: create the dedicated restore-test database.
-- The primary database (manpro) is created by POSTGRES_DB in docker-compose.yml.
CREATE DATABASE manpro_restore_test OWNER manpro;
