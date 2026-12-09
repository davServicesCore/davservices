-- The table Backend\Pdo\LockBackend keeps write locks in.
--
-- This library creates nothing: it has no migration tool and no business
-- deciding when your schema changes. Run this once, by hand or through
-- whatever you already use for the rest of your tables.
--
-- It is written to run unchanged on SQLite, MySQL and PostgreSQL. The lengths
-- are what an index takes everywhere: MySQL's InnoDB will not index more than
-- 768 characters of utf8mb4, and a path longer than 500 is not a path anybody
-- typed.

-- `owner` and `created_by` are two different things, and a server that mixed
-- them up would decide access by a value a client wrote. `owner` is RFC 4918
-- §14.17's `DAV:owner`: "a description of the principal taking out a lock",
-- supplied by the client and kept as it arrived. `created_by` is the principal
-- the server itself authenticated, which is what §6.4's MUST compares against
-- when a locked resource is modified — "a server MUST check that the
-- authenticated principal matches the lock creator".
--
-- It is NULL where the server knew of no principal, which is a deployment
-- without authentication, and then nothing is compared. A table still carrying
-- the column-less shape reads the same way, so nothing breaks before the
-- ALTER — but a LOCK will, because the insert names the column:
--
--     ALTER TABLE davservices_locks ADD COLUMN created_by VARCHAR(255) NULL;

CREATE TABLE davservices_locks (
    token      VARCHAR(255)  NOT NULL PRIMARY KEY,
    root       VARCHAR(500)  NOT NULL,
    scope      VARCHAR(9)    NOT NULL,
    deep       SMALLINT      NOT NULL,
    expires_at BIGINT        NULL,
    owner      TEXT          NULL,
    created_by VARCHAR(255)  NULL
);

-- Every read asks about a path, and every write asks about a token. The token
-- is the primary key; this is the other half.
CREATE INDEX davservices_locks_root ON davservices_locks (root);
