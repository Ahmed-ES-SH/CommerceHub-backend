-- Runs once, when the postgres volume is first created (docker-entrypoint-initdb.d).
-- commercehub is POSTGRES_DB; commercehub_test is the phpunit.xml database (research R4).
CREATE EXTENSION IF NOT EXISTS pg_trgm;

CREATE DATABASE commercehub_test;

\connect commercehub_test

CREATE EXTENSION IF NOT EXISTS pg_trgm;
