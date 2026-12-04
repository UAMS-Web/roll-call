<?php

/**
 * Stand-in for the parts of WP-CLI the plugin calls. error() ends a command there by exiting;
 * here it throws, so a test can see what was said before it.
 */

namespace {
    class WP_CLI_Stop extends RuntimeException {}

    class WP_CLI
    {
        /** @var array<int, array{0: string, 1: string}> */
        public static $said = [];

        public static $commands = [];

        public static function add_command($name, $class)
        {
            self::$commands[$name] = $class;
        }

        public static function log($message)
        {
            self::$said[] = ['log', $message];
        }

        public static function warning($message)
        {
            self::$said[] = ['warning', $message];
        }

        public static function success($message)
        {
            self::$said[] = ['success', $message];
        }

        public static function error($message)
        {
            self::$said[] = ['error', $message];

            throw new WP_CLI_Stop($message);
        }
    }
}

namespace WP_CLI\Utils {
    function format_items($format, $items, $columns)
    {
        \WP_CLI::$said[] = ['table', $format.' '.implode(',', $columns).' '.count($items).' '.$items[0]['field']];
    }
}
