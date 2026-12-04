<?php

/**
 * Stand-in for the file the queue loads before it creates its table: records the statement.
 */
function dbDelta($sql)
{
    WP::$fired['dbDelta'][] = [$sql];

    return [];
}
