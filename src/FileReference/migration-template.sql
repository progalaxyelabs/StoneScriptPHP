-- File References Migration
-- Copy this file to your platform's migrations/ directory
-- Run: php stone migrate

-- Table
CREATE TABLE IF NOT EXISTS file_references (
    id SERIAL PRIMARY KEY,
    tenant_id VARCHAR(255) NOT NULL,
    entity_type VARCHAR(100) NOT NULL,
    entity_id VARCHAR(255) NOT NULL,
    file_id UUID NOT NULL,
    file_name VARCHAR(500) NOT NULL,
    content_type VARCHAR(255) NOT NULL DEFAULT 'application/octet-stream',
    size BIGINT NOT NULL DEFAULT 0,
    uploaded_by VARCHAR(255) NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_file_refs_unique ON file_references(tenant_id, file_id);
CREATE INDEX IF NOT EXISTS idx_file_refs_entity ON file_references(tenant_id, entity_type, entity_id);

-- Functions: NOT in this file. upsert_file_reference, get_file_references and delete_file_reference are shipped in
-- src/FileReference/postgresql/functions/ and every one of them checks the acting identity itself
-- (framework_assert_actor, scope member). A second copy here would install them without that check.
