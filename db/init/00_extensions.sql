-- Runs once, the first time the local Postgres container creates its database.
-- (If you change this file, run "docker compose down -v" so it runs again.)
CREATE EXTENSION IF NOT EXISTS vector;

-- A separate, empty database for the automated tests
CREATE DATABASE listinglab_test;
\c listinglab_test
CREATE EXTENSION IF NOT EXISTS vector;
