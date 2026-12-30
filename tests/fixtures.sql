-- One of most things phpPgAdmin can show, so the crawler has pages to visit.
-- Keep it working on PostgreSQL 9.6, the oldest version tested in CI.

CREATE SCHEMA shop;

CREATE TYPE shop.order_status AS ENUM ('new', 'paid', 'shipped');
CREATE TYPE shop.money_pair AS (amount numeric, currency char(3));
CREATE DOMAIN shop.email AS text CHECK (VALUE ~ '@');

CREATE TABLE shop.customer (
    id serial PRIMARY KEY,
    name text NOT NULL,
    email shop.email UNIQUE,
    created_at timestamptz NOT NULL DEFAULT now()
);
COMMENT ON TABLE shop.customer IS 'People who buy things';
COMMENT ON COLUMN shop.customer.name IS 'Full name';

CREATE TABLE shop.orders (
    id bigserial PRIMARY KEY,
    customer_id int NOT NULL REFERENCES shop.customer(id) ON DELETE CASCADE,
    status shop.order_status NOT NULL DEFAULT 'new',
    total numeric(12,2) CHECK (total >= 0),
    note text,
    data jsonb
);
CREATE INDEX orders_customer_idx ON shop.orders (customer_id);
CREATE INDEX orders_status_idx ON shop.orders (status) WHERE status <> 'shipped';

CREATE SEQUENCE shop.invoice_seq START 1000;

CREATE VIEW shop.open_orders AS
    SELECT o.id, c.name, o.total
    FROM shop.orders o JOIN shop.customer c ON c.id = o.customer_id
    WHERE o.status <> 'shipped';

CREATE MATERIALIZED VIEW shop.order_totals AS
    SELECT customer_id, sum(total) AS total FROM shop.orders GROUP BY customer_id;

CREATE FUNCTION shop.touch() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    NEW.note := coalesce(NEW.note, '') || '.';
    RETURN NEW;
END $$;

CREATE TRIGGER orders_touch BEFORE UPDATE ON shop.orders
    FOR EACH ROW EXECUTE PROCEDURE shop.touch();

CREATE FUNCTION shop.add(a int, b int) RETURNS int LANGUAGE sql IMMUTABLE AS 'SELECT a + b';

CREATE AGGREGATE shop.my_sum (int) (SFUNC = shop.add, STYPE = int, INITCOND = '0');

CREATE OPERATOR shop.=== (LEFTARG = int, RIGHTARG = int, PROCEDURE = shop.add);

CREATE RULE orders_no_delete AS ON DELETE TO shop.orders
    WHERE OLD.status = 'shipped' DO INSTEAD NOTHING;

CREATE TEXT SEARCH CONFIGURATION shop.simple_en (COPY = pg_catalog.english);

INSERT INTO shop.customer (name, email) VALUES
    ('Ana', 'ana@example.com'),
    ('Budi', 'budi@example.com'),
    ('Chen <script>', 'chen@example.com');

INSERT INTO shop.orders (customer_id, status, total, note, data) VALUES
    (1, 'new', 10.50, NULL, '{"items": 1}'),
    (1, 'paid', 99.00, 'gift', '{"items": 3}'),
    (2, 'shipped', 5.00, 'it''s quoted', NULL);

REFRESH MATERIALIZED VIEW shop.order_totals;

CREATE TABLE public.plain (id int, val text);
INSERT INTO public.plain SELECT g, md5(g::text) FROM generate_series(1, 100) g;

-- Big enough for browsing to use the planner's row estimate instead of counting
-- (browse_exact_count_limit is 100000).
CREATE TABLE public.big AS
    SELECT g AS id, md5(g::text) AS val FROM generate_series(1, 200000) g;
ALTER TABLE public.big ADD PRIMARY KEY (id);
ANALYZE public.big;

-- Values the data grid has to tell apart: NULL, empty string, timestamps with
-- fractional seconds and a time zone, long text that gets clipped.
CREATE TABLE public.oddities (
    id int PRIMARY KEY,
    label text,
    at timestamptz,
    at_local timestamp(6),
    long_text text
);
INSERT INTO public.oddities VALUES
    (1, NULL, '2024-02-29 13:45:12.345678+07', '2024-02-29 13:45:12.345678', repeat('long text ', 20) || 'END'),
    (2, '', '2024-03-01 00:00:00+00', '2024-03-01 00:00:00', ''),
    (3, '100% under_score', NULL, NULL, NULL);

-- Columns an UPDATE cannot set: GENERATED ALWAYS identity (PostgreSQL 10+)
-- and generated (12+). EXECUTE, so the file still loads on older versions.
DO $$
BEGIN
    IF current_setting('server_version_num')::int >= 120000 THEN
        EXECUTE 'CREATE TABLE public.locked_cols (
            id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
            label text,
            label_len int GENERATED ALWAYS AS (length(label)) STORED
        )';
        EXECUTE 'INSERT INTO public.locked_cols (label) VALUES (''alpha''), (''beta'')';
    END IF;
END $$;

CREATE ROLE reader LOGIN PASSWORD 'reader';
CREATE ROLE staff;
GRANT staff TO reader;
GRANT USAGE ON SCHEMA shop TO staff;
GRANT SELECT ON ALL TABLES IN SCHEMA shop TO staff;

CREATE DATABASE ppa_other;

-- Named like Cloud SQL's own database, which nobody may open: the database
-- list and the tree hide it (tests/dbrefused.py).
CREATE DATABASE cloudsqladmin;

-- A user that can only get into ppa_other, for tests/dblogin.py. Taking
-- CONNECT away from PUBLIC on the other databases is what makes a normal
-- server-wide login (which goes through "postgres") impossible for it.
CREATE ROLE scoped LOGIN PASSWORD 'scoped';
REVOKE CONNECT ON DATABASE postgres FROM PUBLIC;
REVOKE CONNECT ON DATABASE ppa_test FROM PUBLIC;

-- A plain login for tests/vault.py (ppa_other keeps PUBLIC connect).
CREATE ROLE vault_rot LOGIN PASSWORD 'Rot-pass-1';

-- The owner model, for tests/schemaowner.py: ppa_owned belongs to the NOLOGIN
-- role ppa_owned_owner, the login app is a member, and its sessions in
-- ppa_owned run as ppa_owned_owner, so what it creates belongs to the role.
CREATE ROLE ppa_owned_owner NOLOGIN;
CREATE ROLE app LOGIN PASSWORD 'app';
GRANT ppa_owned_owner TO app;
GRANT CONNECT ON DATABASE postgres TO app;
CREATE DATABASE ppa_owned OWNER ppa_owned_owner;
ALTER ROLE app IN DATABASE ppa_owned SET role = 'ppa_owned_owner';

-- Foreign tables, for tests/foreign.py: ppa_remote is the remote database,
-- ppa_fdw reads from it over postgres_fdw, ppa_fdwnew has nothing set up.
-- Creating foreign objects doesn't connect, so this works during init.
CREATE ROLE fdw_reader LOGIN PASSWORD 'Fdw-reader-1';
CREATE ROLE fdw_odd LOGIN PASSWORD 'it''s a \ pass';
CREATE ROLE fdw_dev LOGIN PASSWORD 'fdw-dev';

CREATE DATABASE ppa_remote;
CREATE DATABASE ppa_fdw;
CREATE DATABASE ppa_fdwnew;
REVOKE CONNECT ON DATABASE ppa_remote FROM PUBLIC;
REVOKE CONNECT ON DATABASE ppa_fdw FROM PUBLIC;
REVOKE CONNECT ON DATABASE ppa_fdwnew FROM PUBLIC;
GRANT CONNECT ON DATABASE ppa_remote TO fdw_reader, fdw_odd;
GRANT CONNECT ON DATABASE postgres, ppa_fdw, ppa_fdwnew TO fdw_dev;

\connect ppa_remote

CREATE TABLE public.customers (id int PRIMARY KEY, name text NOT NULL);
INSERT INTO public.customers VALUES (1, 'Remote Ana'), (2, 'Remote Budi');
CREATE TYPE public.mood AS ENUM ('happy', 'sad');
CREATE TABLE public.moods (id int, m public.mood);
CREATE VIEW public.customer_names AS SELECT name FROM public.customers;
CREATE TABLE public.secret (x int);
CREATE MATERIALIZED VIEW public.mv_open AS SELECT id, name FROM public.customers;
CREATE MATERIALIZED VIEW public.mv_secret AS SELECT x FROM public.secret;

CREATE SCHEMA "Odd ""S""";
CREATE TABLE "Odd ""S"""."Order ""x""" (id int, "Full Name" text);
INSERT INTO "Odd ""S"""."Order ""x""" VALUES (1, 'Odd One');

DO $$
BEGIN
    IF current_setting('server_version_num')::int >= 100000 THEN
        EXECUTE 'CREATE TABLE public.parts (id int) PARTITION BY RANGE (id)';
        EXECUTE 'CREATE TABLE public.parts_1 PARTITION OF public.parts FOR VALUES FROM (0) TO (100)';
    END IF;
END $$;

GRANT SELECT ON ALL TABLES IN SCHEMA public TO fdw_reader, fdw_odd;
REVOKE SELECT ON public.secret, public.mv_secret FROM fdw_reader, fdw_odd;
GRANT USAGE ON SCHEMA "Odd ""S""" TO fdw_reader, fdw_odd;
GRANT SELECT ON ALL TABLES IN SCHEMA "Odd ""S""" TO fdw_reader, fdw_odd;
-- So that Empty on the foreign table can be shown to reach the remote one.
GRANT ALL ON public.customers TO fdw_reader;

\connect ppa_fdw

CREATE EXTENSION postgres_fdw;
CREATE SERVER crm_server FOREIGN DATA WRAPPER postgres_fdw
    OPTIONS (host 'db', port '5432', dbname 'ppa_remote');
CREATE USER MAPPING FOR ppa SERVER crm_server
    OPTIONS (user 'fdw_reader', password 'Fdw-reader-1');
CREATE FOREIGN TABLE public.remote_customers (id int, full_name text OPTIONS (column_name 'name'))
    SERVER crm_server OPTIONS (schema_name 'public', table_name 'customers');
COMMENT ON FOREIGN TABLE public.remote_customers IS 'Customers in the CRM';

CREATE EXTENSION file_fdw;
CREATE SERVER files FOREIGN DATA WRAPPER file_fdw;
CREATE FOREIGN TABLE public.host_file (line text) SERVER files OPTIONS (filename '/etc/hostname');

CREATE TABLE public.local_plain (id int);

GRANT USAGE ON FOREIGN SERVER crm_server TO fdw_dev;
GRANT USAGE, CREATE ON SCHEMA public TO fdw_dev;
CREATE SCHEMA locked;
GRANT USAGE ON SCHEMA locked TO fdw_dev;

\connect ppa_fdwnew

GRANT USAGE, CREATE ON SCHEMA public TO fdw_dev;
