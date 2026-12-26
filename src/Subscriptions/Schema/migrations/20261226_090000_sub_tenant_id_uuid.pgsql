-- StoneScriptPHP 17.8.0 :: Subscriptions :: tenant_id TEXT -> UUID, tenant indexes, foreign keys to tenants(uuid)
--
-- Why: with a TEXT tenant_id no foreign key to tenants(uuid) is possible, so the gateway's tenant removal (it moves only rows
-- reachable through real foreign keys) left the subscription row behind.
--
-- Deploy order: the gateway creates missing tables, deploys functions, then runs migrations. The 17.8.0 functions compare
-- tenant_id::text, so they work on the old TEXT column and on the new UUID column: no window where a subscription check throws.
--
-- Safe to re-run: an already-uuid column is skipped, an existing key is skipped, no tenants table skips the keys, and a
-- table that does not exist is left alone. Nothing is deleted or rewritten: a value that is not a uuid stops the migration
-- with the count and the query that finds the rows.

CREATE OR REPLACE FUNCTION _sub_retype_tenant_id(p_table TEXT, p_column TEXT, p_new_type TEXT)
RETURNS void AS $$
DECLARE
    v_type TEXT;
    v_bad BIGINT;
BEGIN
    IF to_regclass(p_table) IS NULL THEN
        RETURN;
    END IF;
    SELECT c.data_type INTO v_type FROM information_schema.columns c
     WHERE c.table_schema = current_schema() AND c.table_name = p_table AND c.column_name = p_column;
    IF v_type = 'uuid' THEN
        RETURN;
    END IF;
    EXECUTE format('SELECT count(*) FROM %I WHERE %I !~* %L', p_table, p_column,
                   '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$') INTO v_bad;
    IF v_bad > 0 THEN
        RAISE EXCEPTION 'subscriptions: %.% has % value(s) that are not a uuid; nothing was changed. Find them: SELECT id, % FROM % WHERE % !~* ''^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'';',
            p_table, p_column, v_bad, p_column, p_table, p_column;
    END IF;
    PERFORM set_config('lock_timeout', '5s', true);
    EXECUTE format('ALTER TABLE %I ALTER COLUMN %I TYPE UUID USING %I::uuid', p_table, p_column, p_column);
END;
$$ LANGUAGE plpgsql;

SELECT _stonescriptdb_gateway_change_column_type('subscriptions', 'tenant_id', 'UUID', '_sub_retype_tenant_id');
SELECT _stonescriptdb_gateway_change_column_type('subscription_payments', 'tenant_id', 'UUID', '_sub_retype_tenant_id');
SELECT _stonescriptdb_gateway_change_column_type('subscription_orders', 'tenant_id', 'UUID', '_sub_retype_tenant_id');

DROP FUNCTION IF EXISTS _sub_retype_tenant_id(TEXT, TEXT, TEXT);

-- Indexes on the referencing side, then foreign keys to tenants(uuid): ON DELETE NO ACTION (never CASCADE: it would
-- hard-delete the payment ledger and bypass the gateway's archive and restore), NOT VALID so existing orphans do not block the
-- deploy. VALIDATE only when a table has no orphan; otherwise the orphans are reported and the key stays NOT VALID.
DO $$
DECLARE
    v_table TEXT;
    v_name TEXT;
    v_orphans BIGINT;
BEGIN
    FOREACH v_table IN ARRAY ARRAY['subscriptions', 'subscription_payments', 'subscription_orders'] LOOP
        IF to_regclass(v_table) IS NULL THEN
            CONTINUE;
        END IF;
        EXECUTE format('CREATE INDEX IF NOT EXISTS %I ON %I (tenant_id)',
                       CASE v_table WHEN 'subscriptions' THEN 'idx_subscriptions_tenant'
                                    WHEN 'subscription_payments' THEN 'idx_subscription_payments_tenant'
                                    ELSE 'idx_subscription_orders_tenant_id' END, v_table);
        IF to_regclass('public.tenants') IS NULL THEN
            CONTINUE;
        END IF;
        v_name := v_table || '_tenant_fk';
        IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = v_name AND conrelid = to_regclass(v_table)) THEN
            EXECUTE format('ALTER TABLE %I ADD CONSTRAINT %I FOREIGN KEY (tenant_id) REFERENCES tenants (uuid) ON DELETE NO ACTION NOT VALID',
                           v_table, v_name);
        END IF;
        IF EXISTS (SELECT 1 FROM pg_constraint WHERE conname = v_name AND conrelid = to_regclass(v_table) AND NOT convalidated) THEN
            EXECUTE format('SELECT count(*) FROM %I t WHERE NOT EXISTS (SELECT 1 FROM tenants x WHERE x.uuid = t.tenant_id)', v_table) INTO v_orphans;
            IF v_orphans = 0 THEN
                EXECUTE format('ALTER TABLE %I VALIDATE CONSTRAINT %I', v_table, v_name);
            ELSE
                RAISE NOTICE 'subscriptions: % has % row(s) whose tenant no longer exists; % stays NOT VALID until they are removed', v_table, v_orphans, v_name;
            END IF;
        END IF;
    END LOOP;
END $$;
