<?php

return [
    "fnc_set_insert_road_and_create_topology" => file_get_contents(__DIR__ . "/../database/sql/build_road_topology.sql"),

    "tgr_set_insert_road_and_create_topology" => "
        DROP TRIGGER IF EXISTS tgr_set_insert_road_and_create_topology ON utility_info.roads;
        CREATE TRIGGER tgr_set_insert_road_and_create_topology
        AFTER INSERT OR DELETE OR UPDATE
        ON utility_info.roads
        FOR EACH ROW
        EXECUTE FUNCTION fnc_set_insert_road_and_create_topology();
    "
];
