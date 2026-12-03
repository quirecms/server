<?php

declare(strict_types=1);

namespace Quire\Server\Database;

/**
 * Restores a database whole from a dump (PostgreSQL's custom format) on standard input, with
 * PostgreSQL's own tools: "sh -c SCRIPT restore <kept schema> <psql's connection options>…", where
 * PostgreSQL runs. The server's registry is restored so, and the part of a site's database that Quire's
 * own backup doesn't hold.
 *
 * Whole: everything the database holds is dropped first, also what the dump doesn't know, but for the
 * kept schema (none when empty). An undo, or the rollback of a failed update, restores an older version
 * over a newer one, and "pg_restore --clean" drops only the dump's own objects: a table a newer
 * migration added stays, and its next run fails on it; with a key on an older table (the registry's
 * site_network on site, in 0.4.0), it stops that one being dropped, and nothing can go back. Every
 * schema but PostgreSQL's own and the kept one is dropped, and public made again as PostgreSQL makes it.
 *
 * In one transaction: a restore that fails at any point, a dump that can't be read whole included,
 * changes nothing.
 */
final class DatabaseRestore
{
    public const string SCRIPT = <<<'SH'
        keep=$1
        shift
        {
            printf '%s\n' 'SET client_min_messages = warning;' \
                "SELECT set_config('restore.keep', :'keep', false);" \
                "DO \$\$DECLARE s name; BEGIN FOR s IN SELECT nspname FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema' AND nspname <> current_setting('restore.keep') LOOP EXECUTE format('DROP SCHEMA %I CASCADE', s); END LOOP; END\$\$;" \
                'CREATE SCHEMA public AUTHORIZATION pg_database_owner;' \
                'GRANT USAGE ON SCHEMA public TO PUBLIC;'
            pg_restore --file=- || printf '%s\n' "DO \$\$BEGIN RAISE EXCEPTION 'The dump could not be read whole: nothing was restored.'; END\$\$;"
        } | psql --no-psqlrc --quiet --single-transaction --set=ON_ERROR_STOP=1 --set=keep="$keep" "$@" >/dev/null
        SH;
}
