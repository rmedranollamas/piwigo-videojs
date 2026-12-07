<?php
declare(strict_types=1);

/**
 * Lightweight, resettable Piwigo core stubs for PHPUnit testing without a live Piwigo/MySQL instance.
 */

if (!defined('PHPWG_ROOT_PATH')) {
    define('PHPWG_ROOT_PATH', dirname(__DIR__, 2) . '/');
}
if (!defined('PHPWG_PLUGINS_PATH')) {
    define('PHPWG_PLUGINS_PATH', dirname(__DIR__, 3) . '/');
}
if (!defined('VIDEOJS_PATH')) {
    define('VIDEOJS_PATH', dirname(__DIR__, 2) . '/');
}
if (!defined('IMAGES_TABLE')) {
    define('IMAGES_TABLE', 'piwigo_images');
}
if (!defined('CONFIG_TABLE')) {
    define('CONFIG_TABLE', 'piwigo_config');
}
if (!defined('IMAGE_FORMAT_TABLE')) {
    define('IMAGE_FORMAT_TABLE', 'piwigo_image_format');
}
if (!defined('IMAGE_CATEGORY_TABLE')) {
    define('IMAGE_CATEGORY_TABLE', 'piwigo_image_category');
}
if (!defined('CATEGORIES_TABLE')) {
    define('CATEGORIES_TABLE', 'piwigo_categories');
}
if (!defined('TAGS_TABLE')) {
    define('TAGS_TABLE', 'piwigo_tags');
}
if (!defined('PATTERN_ID')) {
    define('PATTERN_ID', '/^\d+$/');
}
if (!defined('ACCESS_ADMINISTRATOR')) {
    define('ACCESS_ADMINISTRATOR', 3);
}
if (!defined('EVENT_HANDLER_PRIORITY_NEUTRAL')) {
    define('EVENT_HANDLER_PRIORITY_NEUTRAL', 50);
}
if (!defined('IMG_MEDIUM')) {
    define('IMG_MEDIUM', 'medium');
}

/**
 * Fake database result set returned by stubbed pwg_query().
 */
final class PiwigoTestResult
{
    /** @var list<array<string, mixed>> */
    private array $rows;
    private int $cursor = 0;

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function __construct(array $rows = [])
    {
        $this->rows = array_values($rows);
    }

    /**
     * @return array<string, mixed>|false
     */
    public function fetchAssoc(): array|false
    {
        if (!isset($this->rows[$this->cursor])) {
            return false;
        }
        return $this->rows[$this->cursor++];
    }

    /**
     * @return list<mixed>|false
     */
    public function fetchRow(): array|false
    {
        $assoc = $this->fetchAssoc();
        return $assoc === false ? false : array_values($assoc);
    }

    public function numRows(): int
    {
        return count($this->rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function allRows(): array
    {
        return $this->rows;
    }
}

/**
 * Central static recorder & configurable fake for Piwigo core functions during tests.
 */
final class PiwigoTestStubs
{
    /** @var list<string> */
    public static array $queries = [];

    /** @var list<array{param: string, value: mixed, updateGlobal: bool}> */
    public static array $confUpdates = [];

    /** @var list<string> */
    public static array $confDeletes = [];

    public static int $pwgTokenChecks = 0;

    /** @var list<int> */
    public static array $statusChecks = [];

    /** @var list<array{param: string, isArray: bool, pattern: ?string, mandatory: bool}> */
    public static array $inputChecks = [];

    /** @var list<array{event: string, callback: mixed, priority: int, includePath: mixed}> */
    public static array $eventHandlers = [];

    /** @var list<array{rawTags: string, allowCreate: bool}> */
    public static array $tagIdsCalls = [];

    /** @var list<array{tags: array<int, mixed>, imageId: int}> */
    public static array $setTagsCalls = [];

    /** @var list<array{tags: array<int, mixed>, imageIds: array<int, mixed>}> */
    public static array $addTagsCalls = [];

    /** @var list<string> */
    public static array $tagNameLookups = [];

    /** @var list<array{table: string, datas: array<string, mixed>, where: array<string, mixed>}> */
    public static array $singleUpdates = [];

    /** @var list<array{table: string, dbfields: array<string, mixed>, datas: array<int, mixed>}> */
    public static array $massUpdates = [];

    /** @var list<array{infos: array<string, mixed>, types: int}> */
    public static array $deletedDerivatives = [];

    /** @var list<string> */
    public static array $redirects = [];

    public static int $accessDeniedCalls = 0;

    /** @var list<list<array<string, mixed>>> Queued row-sets returned sequentially by pwg_query() */
    public static array $queryResults = [];

    /** @var ?\Closure(string): list<array<string, mixed>> */
    public static ?\Closure $queryHandler = null;

    public static string $pwgToken = 'test-pwg-token-0123456789abcdef';
    public static bool $throwOnInvalidToken = false;
    public static bool $throwOnAccessDenied = true;
    public static bool $throwOnInvalidInput = true;
    public static bool $isAdmin = true;
    public static string $rootUrl = './';
    public static string $galleryHomeUrl = 'https://gallery.example.test/';
    public static ?object $watermark = null;

    /** @var array<string, string> */
    public static array $lang = [];

    public static function reset(): void
    {
        self::$queries = [];
        self::$confUpdates = [];
        self::$confDeletes = [];
        self::$pwgTokenChecks = 0;
        self::$statusChecks = [];
        self::$inputChecks = [];
        self::$eventHandlers = [];
        self::$tagIdsCalls = [];
        self::$setTagsCalls = [];
        self::$addTagsCalls = [];
        self::$tagNameLookups = [];
        self::$singleUpdates = [];
        self::$massUpdates = [];
        self::$deletedDerivatives = [];
        self::$redirects = [];
        self::$accessDeniedCalls = 0;
        self::$queryResults = [];
        self::$queryHandler = null;
        self::$pwgToken = 'test-pwg-token-0123456789abcdef';
        self::$throwOnInvalidToken = false;
        self::$throwOnAccessDenied = true;
        self::$throwOnInvalidInput = true;
        self::$isAdmin = true;
        self::$rootUrl = './';
        self::$galleryHomeUrl = 'https://gallery.example.test/';
        self::$watermark = null;
        self::$lang = [];
    }

    /**
     * Enqueues a row-set to be returned by the next pwg_query() call.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function enqueueQueryResult(array $rows): void
    {
        self::$queryResults[] = $rows;
    }
}

if (!class_exists('PluginMaintain')) {
    class PluginMaintain
    {
        protected string $plugin_id;

        public function __construct(string $plugin_id)
        {
            $this->plugin_id = $plugin_id;
        }
    }
}

if (!class_exists('tabsheet')) {
    class tabsheet
    {
        /** @var array<string, array{caption: string, url: string}> */
        public array $sheets = [];
        public string $selected = '';
        public string $id = '';

        public function set_id(string $id): void
        {
            $this->id = $id;
        }

        public function add(string $name, string $caption, string $url, bool $selected = false): void
        {
            $this->sheets[$name] = ['caption' => $caption, 'url' => $url];
            if ($selected) {
                $this->selected = $name;
            }
        }

        public function select(string $name): void
        {
            $this->selected = $name;
        }

        public function assign(): void
        {
        }
    }
}

if (!class_exists('pwg_image')) {
    class pwg_image
    {
        public static function get_rotation_angle_from_code(int|string $code): int
        {
            return match ((int) $code) {
                1 => 90,
                2 => 180,
                3 => 270,
                default => 0,
            };
        }

        public static function get_rotation_code_from_angle(int|float|string $angle): int
        {
            $normalized = (((int) $angle) % 360 + 360) % 360;
            return match ($normalized) {
                90 => 1,
                180 => 2,
                270 => 3,
                default => 0,
            };
        }
    }
}

if (!class_exists('ImageStdParams')) {
    class ImageStdParams
    {
        public static function get_watermark(): ?object
        {
            return PiwigoTestStubs::$watermark;
        }
    }
}

if (!class_exists('DerivativeImage')) {
    class DerivativeImage
    {
        /**
         * @param array<string, mixed>|object $srcImage
         */
        public static function url(string $type, array|object $srcImage): string
        {
            if (is_array($srcImage) && isset($srcImage['path']) && is_string($srcImage['path'])) {
                return PiwigoTestStubs::$rootUrl . 'i.php?/' . ltrim($srcImage['path'], './') . '-' . $type;
            }
            return PiwigoTestStubs::$rootUrl . 'i.php?/' . $type;
        }
    }
}

if (!function_exists('l10n')) {
    function l10n(string $key, mixed ...$args): string
    {
        $text = PiwigoTestStubs::$lang[$key] ?? $key;
        if ($args !== []) {
            return vsprintf($text, $args);
        }
        return $text;
    }
}

if (!function_exists('pwg_db_real_escape_string')) {
    function pwg_db_real_escape_string(string $str): string
    {
        return strtr($str, [
            '\\'   => '\\\\',
            "\0"   => '\\0',
            "\n"   => '\\n',
            "\r"   => '\\r',
            "'"    => "\\'",
            '"'    => '\\"',
            "\x1a" => '\\Z',
        ]);
    }
}

if (!function_exists('pwg_query')) {
    function pwg_query(string $query): PiwigoTestResult
    {
        PiwigoTestStubs::$queries[] = $query;
        if (PiwigoTestStubs::$queryHandler !== null) {
            $rows = (PiwigoTestStubs::$queryHandler)($query);
            return new PiwigoTestResult(is_array($rows) ? $rows : []);
        }
        if (PiwigoTestStubs::$queryResults !== []) {
            $rows = array_shift(PiwigoTestStubs::$queryResults);
            return new PiwigoTestResult($rows);
        }
        return new PiwigoTestResult([]);
    }
}

if (!function_exists('conf_update_param')) {
    function conf_update_param(string $param, mixed $value, bool $updateGlobal = false): void
    {
        PiwigoTestStubs::$confUpdates[] = [
            'param'        => $param,
            'value'        => $value,
            'updateGlobal' => $updateGlobal,
        ];
        if ($updateGlobal) {
            if (!isset($GLOBALS['conf']) || !is_array($GLOBALS['conf'])) {
                $GLOBALS['conf'] = [];
            }
            $GLOBALS['conf'][$param] = $value;
        }
    }
}

if (!function_exists('conf_delete_param')) {
    function conf_delete_param(string $param): void
    {
        PiwigoTestStubs::$confDeletes[] = $param;
        if (isset($GLOBALS['conf']) && is_array($GLOBALS['conf'])) {
            unset($GLOBALS['conf'][$param]);
        }
    }
}

if (!function_exists('safe_unserialize')) {
    function safe_unserialize(mixed $data): mixed
    {
        if (is_array($data)) {
            return $data;
        }
        if (!is_string($data) || $data === '') {
            return false;
        }
        return @unserialize($data, ['allowed_classes' => false]);
    }
}

if (!function_exists('check_pwg_token')) {
    function check_pwg_token(?string $token = null): void
    {
        PiwigoTestStubs::$pwgTokenChecks++;
        if (PiwigoTestStubs::$throwOnInvalidToken) {
            $provided = $token ?? ($_POST['pwg_token'] ?? ($_REQUEST['pwg_token'] ?? null));
            if (!is_string($provided) || !hash_equals(PiwigoTestStubs::$pwgToken, $provided)) {
                throw new \RuntimeException('Invalid security token');
            }
        }
    }
}

if (!function_exists('check_status')) {
    function check_status(int $level): void
    {
        PiwigoTestStubs::$statusChecks[] = $level;
    }
}

if (!function_exists('check_input_parameter')) {
    /**
     * @param array<string, mixed> $container
     */
    function check_input_parameter(
        string $param,
        array $container,
        bool $isArray = false,
        ?string $pattern = null,
        bool $mandatory = false,
    ): void {
        PiwigoTestStubs::$inputChecks[] = [
            'param'     => $param,
            'isArray'   => $isArray,
            'pattern'   => $pattern,
            'mandatory' => $mandatory,
        ];

        $present = array_key_exists($param, $container) && $container[$param] !== '' && $container[$param] !== null;
        if (!$present) {
            if ($mandatory && PiwigoTestStubs::$throwOnInvalidInput) {
                throw new \InvalidArgumentException("Missing mandatory parameter: {$param}");
            }
            return;
        }

        $value = $container[$param];
        if ($isArray) {
            if (!is_array($value)) {
                if (PiwigoTestStubs::$throwOnInvalidInput) {
                    throw new \InvalidArgumentException("Parameter {$param} must be an array");
                }
                return;
            }
            if ($pattern !== null) {
                foreach ($value as $item) {
                    if (!is_scalar($item) || !preg_match($pattern, (string) $item)) {
                        if (PiwigoTestStubs::$throwOnInvalidInput) {
                            throw new \InvalidArgumentException("Invalid array item in parameter: {$param}");
                        }
                    }
                }
            }
            return;
        }

        if (!is_scalar($value) || ($pattern !== null && !preg_match($pattern, (string) $value))) {
            if (PiwigoTestStubs::$throwOnInvalidInput) {
                throw new \InvalidArgumentException("Invalid parameter: {$param}");
            }
        }
    }
}

if (!function_exists('get_pwg_token')) {
    function get_pwg_token(): string
    {
        return PiwigoTestStubs::$pwgToken;
    }
}

if (!function_exists('get_tag_ids')) {
    /**
     * @return list<int>
     */
    function get_tag_ids(string $rawTags, bool $allowCreate = true): array
    {
        PiwigoTestStubs::$tagIdsCalls[] = [
            'rawTags'     => $rawTags,
            'allowCreate' => $allowCreate,
        ];
        if (trim($rawTags) === '') {
            return [];
        }
        $parts = array_filter(array_map('trim', explode(',', $rawTags)), static fn(string $t): bool => $t !== '');
        $ids = [];
        foreach ($parts as $idx => $part) {
            $ids[] = $idx + 1;
        }
        return $ids;
    }
}

if (!function_exists('set_tags')) {
    /**
     * @param array<int, mixed> $tags
     */
    function set_tags(array $tags, int $imageId): void
    {
        PiwigoTestStubs::$setTagsCalls[] = [
            'tags'    => $tags,
            'imageId' => $imageId,
        ];
    }
}

if (!function_exists('add_tags')) {
    /**
     * @param array<int, mixed> $tags
     * @param array<int, mixed> $imageIds
     */
    function add_tags(array $tags, array $imageIds): void
    {
        PiwigoTestStubs::$addTagsCalls[] = [
            'tags'     => $tags,
            'imageIds' => $imageIds,
        ];
    }
}

if (!function_exists('tag_id_from_tag_name')) {
    function tag_id_from_tag_name(string $tagName): int
    {
        PiwigoTestStubs::$tagNameLookups[] = $tagName;
        return count(PiwigoTestStubs::$tagNameLookups);
    }
}

if (!function_exists('add_event_handler')) {
    function add_event_handler(string $event, mixed $callback, int $priority = 50, mixed $includePath = null): void
    {
        PiwigoTestStubs::$eventHandlers[] = [
            'event'       => $event,
            'callback'    => $callback,
            'priority'    => $priority,
            'includePath' => $includePath,
        ];
    }
}

if (!function_exists('embellish_url')) {
    function embellish_url(string $url): string
    {
        return $url;
    }
}

if (!function_exists('get_root_url')) {
    function get_root_url(): string
    {
        return PiwigoTestStubs::$rootUrl;
    }
}

if (!function_exists('get_gallery_home_url')) {
    function get_gallery_home_url(): string
    {
        return PiwigoTestStubs::$galleryHomeUrl;
    }
}

if (!function_exists('url_is_remote')) {
    function url_is_remote(string $url): bool
    {
        return (bool) preg_match('#^(?:https?|ftps?)://#i', $url);
    }
}

if (!function_exists('get_extension')) {
    function get_extension(string $filename): string
    {
        return pathinfo($filename, PATHINFO_EXTENSION);
    }
}

if (!function_exists('get_filename_wo_extension')) {
    function get_filename_wo_extension(string $filename): string
    {
        return pathinfo($filename, PATHINFO_FILENAME);
    }
}

if (!function_exists('mkgetdir')) {
    function mkgetdir(string $dir, int $flags = 0): bool
    {
        if (is_dir($dir)) {
            return true;
        }
        return @mkdir($dir, 0775, true);
    }
}

if (!function_exists('single_update')) {
    /**
     * @param array<string, mixed> $datas
     * @param array<string, mixed> $where
     */
    function single_update(string $table, array $datas, array $where): void
    {
        PiwigoTestStubs::$singleUpdates[] = [
            'table' => $table,
            'datas' => $datas,
            'where' => $where,
        ];
    }
}

if (!function_exists('mass_updates')) {
    /**
     * @param array<string, mixed> $dbfields
     * @param array<int, mixed>    $datas
     */
    function mass_updates(string $table, array $dbfields, array $datas): void
    {
        PiwigoTestStubs::$massUpdates[] = [
            'table'    => $table,
            'dbfields' => $dbfields,
            'datas'    => $datas,
        ];
    }
}

if (!function_exists('query2array')) {
    /**
     * @return array<int|string, mixed>
     */
    function query2array(string $query, ?string $keyName = null, ?string $valueName = null): array
    {
        $result = pwg_query($query);
        $out = [];
        foreach ($result->allRows() as $row) {
            $val = $valueName !== null ? ($row[$valueName] ?? null) : $row;
            if ($keyName !== null && array_key_exists($keyName, $row)) {
                $out[(string) $row[$keyName]] = $val;
            } else {
                $out[] = $val;
            }
        }
        return $out;
    }
}

if (!function_exists('array_from_query')) {
    /**
     * @return list<mixed>
     */
    function array_from_query(string $query, string $fieldname): array
    {
        return array_values(query2array($query, null, $fieldname));
    }
}

if (!function_exists('pwg_db_fetch_assoc')) {
    /**
     * @return array<string, mixed>|false
     */
    function pwg_db_fetch_assoc(mixed $result): array|false
    {
        if ($result instanceof PiwigoTestResult) {
            return $result->fetchAssoc();
        }
        return false;
    }
}

if (!function_exists('pwg_db_fetch_row')) {
    /**
     * @return list<mixed>|false
     */
    function pwg_db_fetch_row(mixed $result): array|false
    {
        if ($result instanceof PiwigoTestResult) {
            return $result->fetchRow();
        }
        return false;
    }
}

if (!function_exists('pwg_db_num_rows')) {
    function pwg_db_num_rows(mixed $result): int
    {
        if ($result instanceof PiwigoTestResult) {
            return $result->numRows();
        }
        return 0;
    }
}

if (!function_exists('delete_element_derivatives')) {
    /**
     * @param array<string, mixed> $infos
     */
    function delete_element_derivatives(array $infos, int $types = 0): void
    {
        PiwigoTestStubs::$deletedDerivatives[] = [
            'infos' => $infos,
            'types' => $types,
        ];
    }
}

if (!function_exists('access_denied')) {
    function access_denied(): void
    {
        PiwigoTestStubs::$accessDeniedCalls++;
        if (PiwigoTestStubs::$throwOnAccessDenied) {
            throw new \RuntimeException('Access denied');
        }
    }
}

if (!function_exists('get_boolean')) {
    function get_boolean(mixed $input, bool $default = true): bool
    {
        if (is_bool($input)) {
            return $input;
        }
        $normalized = strtolower(trim((string) $input));
        if ($normalized === 'true' || $normalized === '1' || $normalized === 'yes') {
            return true;
        }
        if ($normalized === 'false' || $normalized === '0' || $normalized === 'no') {
            return false;
        }
        return $default;
    }
}

if (!function_exists('is_admin')) {
    function is_admin(): bool
    {
        return PiwigoTestStubs::$isAdmin;
    }
}

if (!function_exists('redirect')) {
    function redirect(string $url): void
    {
        PiwigoTestStubs::$redirects[] = $url;
    }
}

if (!function_exists('get_admin_plugin_menu_link')) {
    function get_admin_plugin_menu_link(string $file): string
    {
        return 'admin.php?page=plugin-' . basename(dirname($file));
    }
}

if (!function_exists('add_url_params')) {
    /**
     * @param array<string, scalar> $params
     */
    function add_url_params(string $url, array $params): string
    {
        $sep = str_contains($url, '?') ? '&amp;' : '?';
        return $url . $sep . http_build_query($params, '', '&amp;');
    }
}

if (!function_exists('get_action_url')) {
    function get_action_url(int $id, string $part, bool $download = false, ?int $formatId = null): string
    {
        $url = PiwigoTestStubs::$rootUrl . 'action.php?id=' . $id . '&part=' . rawurlencode($part);
        if ($formatId !== null) {
            $url .= '&format=' . $formatId;
        }
        if ($download) {
            $url .= '&download';
        }
        return $url;
    }
}

if (!function_exists('get_element_path')) {
    /**
     * @param array<string, mixed> $elementInfo
     */
    function get_element_path(array $elementInfo): string
    {
        return (string) ($elementInfo['path'] ?? '');
    }
}

if (!function_exists('original_to_format')) {
    function original_to_format(string $path, string $ext): string
    {
        $dir = dirname($path);
        $base = pathinfo($path, PATHINFO_FILENAME);
        return $dir . '/pwg_format/' . $base . '.' . $ext;
    }
}

if (!function_exists('load_language')) {
    function load_language(string $filename, string $dirname = ''): bool
    {
        return true;
    }
}

if (!function_exists('display_select_cat_wrapper')) {
    /**
     * @param array<int, mixed> $selectedCats
     */
    function display_select_cat_wrapper(string $query, array $selectedCats, string $blockname, bool $fullname = true): void
    {
        pwg_query($query);
    }
}
