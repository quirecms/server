<?php

declare(strict_types=1);

namespace Quire\Server\Database;

/**
 * Restores a database whole from a dump (PostgreSQL's custom format) on standard input, with
 * PostgreSQL's own tools: "sh -c SCRIPT restore <kept schema> <owners> <psql's connection options>…",
 * where PostgreSQL runs. The server's registry is restored so, and the part of a site's database that
 * Quire's own backup doesn't hold.
 *
 * Owners: AS_DUMPED keeps the dump's owners and grants (the registry: its superuser restores it).
 * AS_THE_ROLE makes the role that restores own everything, with no grants: a site's dump restored as
 * another site (a copy, a move) names roles that aren't its own, and a custom-format dump keeps its
 * owners whatever pg_dump was told.
 *
 * Whole: everything the database holds is dropped first, also what the dump doesn't know, but for the
 * kept schema (none when empty). An undo, or the rollback of a failed update, restores an older version
 * over a newer one, and "pg_restore --clean" drops only the dump's own objects: a table a newer
 * migration added stays, and its next run fails on it; with a key on an older table (the registry's
 * site_network on site, in 0.4.0), it stops that one being dropped, and nothing can go back. Every
 * schema but PostgreSQL's own and the kept one is dropped, and public made again as PostgreSQL makes it.
 *
 * The kept schema keeps all it has: dropping the others would take away what in it depends on them (a
 * key on a table of theirs, a default calling a function of theirs, a view, a type), and nothing would
 * make it again. The restore refuses then, saying what. An extension in public is dropped and made
 * again by the dump: as a role that isn't a superuser, only a trusted one can be (else it fails).
 *
 * In one transaction: a restore that fails at any point, a dump that can't be read whole included,
 * changes nothing.
 */
final class DatabaseRestore
{
    public const string AS_DUMPED = 'as-dumped';

    public const string AS_THE_ROLE = 'as-the-role';

    public const string SCRIPT = <<<'SH'
        keep=$1
        case $2 in
            as-dumped) dump() { pg_restore --file=-; } ;;
            as-the-role) dump() { pg_restore --file=- --no-owner --no-privileges; } ;;
            *) printf 'Owners: as-dumped or as-the-role, not "%s".\n' "$2" >&2; exit 2 ;;
        esac
        shift 2
        {
            printf '%s\n' 'SET client_min_messages = warning;' \
                "SELECT set_config('restore.keep', :'keep', false);" \
                "DO \$\$DECLARE found text; BEGIN SELECT string_agg(DISTINCT dep.identity || ' (on ' || ref.identity || ')', ', ') INTO found FROM pg_depend d CROSS JOIN LATERAL pg_identify_object(d.classid, d.objid, d.objsubid) dep CROSS JOIN LATERAL pg_identify_object(d.refclassid, d.refobjid, d.refobjsubid) ref WHERE d.deptype IN ('n', 'a') AND coalesce(dep.schema, (SELECT c.relnamespace::regnamespace::text FROM pg_class c WHERE c.oid = CASE d.classid WHEN 'pg_attrdef'::regclass THEN (SELECT adrelid FROM pg_attrdef WHERE oid = d.objid) WHEN 'pg_rewrite'::regclass THEN (SELECT ev_class FROM pg_rewrite WHERE oid = d.objid) WHEN 'pg_trigger'::regclass THEN (SELECT tgrelid FROM pg_trigger WHERE oid = d.objid) WHEN 'pg_policy'::regclass THEN (SELECT polrelid FROM pg_policy WHERE oid = d.objid) END)) = current_setting('restore.keep') AND coalesce(ref.schema, CASE ref.type WHEN 'schema' THEN ref.identity END) !~ '^pg_' AND coalesce(ref.schema, CASE ref.type WHEN 'schema' THEN ref.identity END) NOT IN ('information_schema', current_setting('restore.keep')); IF found IS NOT NULL THEN RAISE EXCEPTION 'Nothing was restored: in the kept schema, % depend on what the restore replaces, and would be lost.', found; END IF; END\$\$;" \
                "DO \$\$DECLARE s name; BEGIN FOR s IN SELECT nspname FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema' AND nspname <> current_setting('restore.keep') LOOP EXECUTE format('DROP SCHEMA %I CASCADE', s); END LOOP; END\$\$;" \
                'CREATE SCHEMA public AUTHORIZATION pg_database_owner;' \
                'GRANT USAGE ON SCHEMA public TO PUBLIC;'
            dump || printf '%s\n' "DO \$\$BEGIN RAISE EXCEPTION 'The dump could not be read whole: nothing was restored.'; END\$\$;"
        } | psql --no-psqlrc --quiet --single-transaction --set=ON_ERROR_STOP=1 --set=keep="$keep" "$@" >/dev/null
        SH;
}
