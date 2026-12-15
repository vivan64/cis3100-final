-- 001: The ListingLab schema for PostgreSQL + pgvector.
-- Never edit this file after it has run anywhere. To change the schema later,
-- add a new file such as 002_add_something.sql.

CREATE EXTENSION IF NOT EXISTS vector;

-- Accounts (same fields as Labs 3-4, now in snake_case because Postgres lowercases names)
CREATE TABLE IF NOT EXISTS users (
    id                  BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    first_name          VARCHAR(100) NOT NULL,
    last_name           VARCHAR(100) NOT NULL,
    email               VARCHAR(255) NOT NULL UNIQUE,
    password_hash       VARCHAR(255) NOT NULL,
    role                VARCHAR(10)  NOT NULL DEFAULT 'user' CHECK (role IN ('user', 'admin')),
    admin_status        VARCHAR(10)  NOT NULL DEFAULT 'none' CHECK (admin_status IN ('none', 'pending', 'approved', 'revoked')),
    plan                VARCHAR(20)  NOT NULL DEFAULT 'free' CHECK (plan IN ('free', 'pro', 'business')),
    email_verified      BOOLEAN      NOT NULL DEFAULT FALSE,
    email_code_hash     VARCHAR(255),
    email_code_expires  TIMESTAMPTZ,
    email_code_attempts INT          NOT NULL DEFAULT 0,
    reset_code_hash     VARCHAR(255),
    reset_code_expires  TIMESTAMPTZ,
    reset_code_attempts INT          NOT NULL DEFAULT 0,
    totp_secret         VARCHAR(64),
    is_online           BOOLEAN      NOT NULL DEFAULT FALSE,
    created_at          TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    last_login_at       TIMESTAMPTZ,
    last_logout_at      TIMESTAMPTZ
);

-- PHP sessions live here so the web containers stay stateless
CREATE TABLE IF NOT EXISTS sessions (
    id         VARCHAR(128) PRIMARY KEY,
    data       TEXT         NOT NULL,
    updated_at TIMESTAMPTZ  NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS sessions_updated_at_idx ON sessions (updated_at);

-- Every uploaded file and what the AI worker found in it
CREATE TABLE IF NOT EXISTS assets (
    id                   UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id              BIGINT       NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    filename             VARCHAR(255) NOT NULL,
    mime_type            VARCHAR(100) NOT NULL,
    size_bytes           BIGINT       NOT NULL DEFAULT 0,
    storage_uri          TEXT,
    service              VARCHAR(30)  NOT NULL,
    marketplace          VARCHAR(20)  NOT NULL DEFAULT 'general',
    status               VARCHAR(12)  NOT NULL DEFAULT 'PENDING'
                         CHECK (status IN ('PENDING', 'PROCESSING', 'RETRYING', 'COMPLETED', 'FAILED')),
    attempts             INT          NOT NULL DEFAULT 0,
    next_attempt_at      TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    error                TEXT,

    -- Gemini's JSON answer, parsed into real columns
    title                VARCHAR(200),
    category             VARCHAR(120),
    tags                 TEXT[]       NOT NULL DEFAULT '{}',
    summary              TEXT,
    price_low            NUMERIC(10, 2),
    price_high           NUMERIC(10, 2),
    extracted_metadata   JSONB,
    ai_model             VARCHAR(100),

    -- Embeddings for semantic and cross-modal search
    text_embedding       vector(768),
    multimodal_embedding vector(1408),

    created_at           TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    updated_at           TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    completed_at         TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS assets_user_created_idx ON assets (user_id, created_at DESC);
CREATE INDEX IF NOT EXISTS assets_queue_idx ON assets (status, next_attempt_at);
CREATE INDEX IF NOT EXISTS assets_tags_idx ON assets USING gin (tags);
CREATE INDEX IF NOT EXISTS assets_metadata_idx ON assets USING gin (extracted_metadata);

-- HNSW = fast approximate nearest-neighbour search; cosine distance is the <=> operator
CREATE INDEX IF NOT EXISTS assets_text_embedding_hnsw ON assets USING hnsw (text_embedding vector_cosine_ops);
CREATE INDEX IF NOT EXISTS assets_multimodal_embedding_hnsw ON assets USING hnsw (multimodal_embedding vector_cosine_ops);
