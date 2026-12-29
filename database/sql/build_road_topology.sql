CREATE OR REPLACE FUNCTION public.fnc_set_insert_road_and_create_topology()
RETURNS void
LANGUAGE plpgsql
AS $$
DECLARE
    tolerance constant double precision := 0.00001;
    input_count bigint;
    endpoint record;
    vertex_id bigint;
BEGIN
    -- Each road save replaces the whole derived graph. Serialize concurrent rebuilds.
    PERFORM pg_advisory_xact_lock(hashtext('utility_info.roads_network_noded'), 0);

    IF to_regclass('utility_info.roads_network_noded') IS NULL THEN
        CREATE TABLE utility_info.roads_network_noded (
            id bigserial PRIMARY KEY,
            old_id integer,
            sub_id integer,
            source bigint,
            target bigint,
            the_geom geometry(LineString, 4326),
            distance double precision
        );
        CREATE INDEX roads_network_noded_the_geom_idx ON utility_info.roads_network_noded USING gist (the_geom);
        CREATE INDEX roads_network_noded_source_idx ON utility_info.roads_network_noded (source);
        CREATE INDEX roads_network_noded_target_idx ON utility_info.roads_network_noded (target);
    END IF;

    IF to_regclass('utility_info.roads_network_noded_vertices_pgr') IS NULL THEN
        CREATE TABLE utility_info.roads_network_noded_vertices_pgr (
            id bigserial PRIMARY KEY,
            cnt integer,
            chk integer,
            ein integer,
            eout integer,
            the_geom geometry(Point, 4326)
        );
        CREATE INDEX roads_network_noded_vertices_pgr_the_geom_idx
            ON utility_info.roads_network_noded_vertices_pgr USING gist (the_geom);
    END IF;

    CREATE TEMP TABLE imis_topology_lines ON COMMIT DROP AS
        SELECT row_number() OVER (ORDER BY road.code, part.path)::integer AS id, part.geom
        FROM utility_info.roads AS road
        CROSS JOIN LATERAL ST_Dump(road.geom) AS part
        WHERE NOT ST_IsEmpty(part.geom) AND ST_Length(part.geom) > 0;
    CREATE INDEX ON imis_topology_lines USING gist (geom);
    ANALYZE imis_topology_lines;
    SELECT count(*) INTO input_count FROM pg_temp.imis_topology_lines;

    -- Preserve the old noding rule: split at the nearest point to each nearby
    -- road, unless both roads already share an exact endpoint.
    CREATE TEMP TABLE imis_topology_segments ON COMMIT DROP AS
        WITH cut_locations AS (
            SELECT a.id, ST_LineLocatePoint(a.geom, ST_ClosestPoint(a.geom, b.geom)) AS fraction
            FROM pg_temp.imis_topology_lines AS a
            JOIN pg_temp.imis_topology_lines AS b
              ON a.id <> b.id AND ST_DWithin(a.geom, b.geom, tolerance)
            WHERE ST_StartPoint(a.geom) NOT IN (ST_StartPoint(b.geom), ST_EndPoint(b.geom))
              AND ST_EndPoint(a.geom) NOT IN (ST_StartPoint(b.geom), ST_EndPoint(b.geom))
        ), split_fractions AS (
            SELECT id, fraction FROM cut_locations
            UNION
            SELECT id, 0::double precision FROM pg_temp.imis_topology_lines
            UNION
            SELECT id, 1::double precision FROM pg_temp.imis_topology_lines
        ), intervals AS (
            SELECT id, fraction,
                   lead(fraction) OVER (PARTITION BY id ORDER BY fraction) AS next_fraction,
                   row_number() OVER (PARTITION BY id ORDER BY fraction)::integer AS sub_id
            FROM split_fractions
        ), pieces AS (
            SELECT i.id AS old_id, i.sub_id,
                   ST_LineSubstring(l.geom, i.fraction, i.next_fraction) AS geom
            FROM intervals AS i
            JOIN pg_temp.imis_topology_lines AS l ON l.id = i.id
            WHERE i.next_fraction > i.fraction
        )
        SELECT row_number() OVER (ORDER BY old_id, sub_id) AS id, old_id, sub_id,
               geom::geometry(LineString, 4326) AS geom, distance
        FROM (
            SELECT old_id, sub_id, geom, ST_Length(geom::geography) AS distance
            FROM pieces
            WHERE ST_GeometryType(geom) = 'ST_LineString'
        ) AS measured
        WHERE distance > 0;

    -- Seed vertices in original road order, then process endpoints introduced by
    -- splitting, as the old two passes through pgr_createTopology did.
    CREATE TEMP TABLE imis_topology_endpoints ON COMMIT DROP AS
        SELECT v.*, NULL::bigint AS vertex
        FROM pgr_extractVertices(format(
            'SELECT id::bigint, geom FROM pg_temp.imis_topology_lines
             UNION ALL
             SELECT id + %s, geom FROM pg_temp.imis_topology_segments
             ORDER BY id', input_count
        )) AS v;
    CREATE UNIQUE INDEX ON imis_topology_endpoints (id);

    -- Preserve the published table objects and their grants and indexes. Other
    -- transactions can read the previous graph until this rebuild commits.
    DELETE FROM utility_info.roads_network_noded;
    DELETE FROM utility_info.roads_network_noded_vertices_pgr;

    -- pgRouting 4 extracts exact endpoints. Map nearby endpoints to a common
    -- representative using the same geographic tolerance as the old builder.
    FOR endpoint IN
        SELECT id, geom
        FROM pg_temp.imis_topology_endpoints
        ORDER BY least(
            2 * (SELECT min(edge) FROM unnest(out_edges) AS edge),
            2 * (SELECT min(edge) FROM unnest(in_edges) AS edge) + 1
        ), id
    LOOP
        SELECT v.id INTO vertex_id
        FROM utility_info.roads_network_noded_vertices_pgr AS v
        WHERE ST_DWithin(v.the_geom, endpoint.geom, tolerance)
        ORDER BY v.the_geom <-> endpoint.geom, v.id
        LIMIT 1;

        IF vertex_id IS NULL THEN
            INSERT INTO utility_info.roads_network_noded_vertices_pgr (the_geom)
            VALUES (endpoint.geom)
            RETURNING id INTO vertex_id;
        END IF;

        UPDATE pg_temp.imis_topology_endpoints SET vertex = vertex_id WHERE id = endpoint.id;
    END LOOP;

    WITH starts AS (
        SELECT vertex, unnest(out_edges) AS edge_id FROM pg_temp.imis_topology_endpoints
    ), ends AS (
        SELECT vertex, unnest(in_edges) AS edge_id FROM pg_temp.imis_topology_endpoints
    )
    INSERT INTO utility_info.roads_network_noded (old_id, sub_id, source, target, the_geom, distance)
    SELECT edge.old_id, edge.sub_id, starts.vertex, ends.vertex, edge.geom, edge.distance
    FROM pg_temp.imis_topology_segments AS edge
    JOIN starts ON starts.edge_id = edge.id + input_count
    JOIN ends ON ends.edge_id = edge.id + input_count
    ORDER BY edge.id;

    DROP TABLE pg_temp.imis_topology_endpoints, pg_temp.imis_topology_segments, pg_temp.imis_topology_lines;
END;
$$;
