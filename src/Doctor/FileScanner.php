<?php

declare(strict_types=1);

namespace KeapExit\Doctor;

/**
 * Token-level scan of one PHP file (ext-tokenizer). Comments and docblocks are never matched, which is where a
 * line grep for "xml" / "DataService" goes wrong on old plugins full of commented-out calls.
 */
final class FileScanner
{
    private const RAW_METHOD = '/^([A-Z][A-Za-z]*Service)\.([a-z][A-Za-z0-9]*)$/';

    /** Classes whose declaration marks a file as an XML-RPC client library, not application code. */
    private const SDK_CLASS = '/^(iSDK|xmlrpc_client|xmlrpcmsg|xmlrpcval|xmlrpcresp|IXR_Client|IXR_Message|Infusionsoft_(?:Generated_\w+|\w+Service(?:Base)?|App|AppPool|Classloader|Exception|SdkEvent|Lookup|Util|Service|DataServiceObject))$/i';

    private const SDK_NAMESPACE = '/^(Infusionsoft(\\\\|$)|NovakSolutions\\\\Infusionsoft|PhpXmlRpc(\\\\|$)|Zend\\\\XmlRpc|Laminas\\\\XmlRpc)/';

    /**
     * iSDK method names that only iSDK uses (ds*, *Con, grp*, camp*, aff*, appEcho, runAS). Every other iSDK name
     * (optIn, sendEmail, findByEmail, uploadFile, ...) is common enough elsewhere that it needs iSDK proof in the same
     * file or an iSDK-looking receiver ($isdk, $this->sdk, $app = new iSDK).
     */
    private const ISDK_DISTINCTIVE = '/^(ds|grp|camp|aff|appEcho$|runAS$)|Con$/i';

    /** iSDK names that are also methods of PHP built-in classes (Exception::getFile, SplFileObject...): receiver proof only. */
    private const ISDK_BUILTIN_CLASH = ['getfile', 'replacefile'];

    private const TEST_PATH = '#(^|/)(tests?|spec|examples?|samples?|demos?)/#i';

    private const AUTH_CALLS = [
        'cfgcon' => 'api_key',
        'requestaccesstoken' => 'oauth',
        'refreshaccesstoken' => 'oauth',
        'getauthorizationurl' => 'oauth',
    ];

    /** @var list<\PhpToken> */
    private array $t = [];

    public function __construct(private readonly MethodIndex $index)
    {
    }

    /**
     * @param array<string, string> $learned  lowercased method name => XML-RPC method, learned from SDK copies bundled in the
     *                                        same project (forks of iSDK add their own wrappers, e.g. getWebTrackingServiceTag)
     */
    public function scan(string $relativePath, string $code, array $learned = []): FileResult
    {
        $this->t = array_values(array_filter(
            \PhpToken::tokenize($code),
            static fn (\PhpToken $tok): bool => !$tok->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML]),
        ));
        $lines = explode("\n", $code);
        $inTests = preg_match(self::TEST_PATH, $relativePath) === 1;
        $sdkReason = $this->sdkReason();

        $findings = [];
        $candidates = [];
        $evidence = [];
        $auth = [];
        $endpoints = [];
        $bindings = [];
        /** @var array<int, true> $consumed token indexes already explained by a wider match */
        $consumed = [];
        $stmtStart = 0;
        $n = count($this->t);
        $isdkVars = [];
        $fileMentionsIsdk = false;
        foreach ($this->t as $k => $tok) {
            if (($tok->is(T_STRING) && strcasecmp($tok->text, 'iSDK') === 0) || ($tok->is(T_STRING) && strcasecmp($tok->text, 'cfgCon') === 0)) {
                $fileMentionsIsdk = true;
                if ($this->is($k - 1, T_NEW) && ($var = $this->assignedReceiver($this->statementStart($k))) !== null) {
                    $isdkVars[$var] = true;
                }
            }
        }

        $make = function (int $at, string $method, ?string $table, string $via) use ($relativePath, $lines, $inTests): Finding {
            $line = $this->t[$at]->line;
            $snippet = trim($lines[$line - 1] ?? '');
            if (strlen($snippet) > 140) {
                $snippet = substr($snippet, 0, 137) . '...';
            }
            return new Finding($relativePath, $line, $method, $table, $via, $snippet, $inTests);
        };

        for ($i = 0; $i < $n; $i++) {
            $tok = $this->t[$i];
            if ($tok->text === ';' || $tok->text === '{' || $tok->text === '}') {
                $stmtStart = $i + 1;
                continue;
            }

            // Evidence that a client exists in the project.
            if ($tok->is(T_STRING) && strcasecmp($tok->text, 'iSDK') === 0) {
                $evidence['isdk'] = true;
            }
            if ($tok->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && strcasecmp(ltrim($tok->text, '\\'), 'Infusionsoft\\Infusionsoft') === 0) {
                $evidence['php-sdk'] = true;
            }

            // Hand-built XML bodies: <methodName>ContactService.add</methodName>, also "DataService.$op" interpolated.
            if ($tok->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_START_HEREDOC])
                && preg_match_all('#<methodName>\s*([A-Z][A-Za-z]*Service)\.([A-Za-z0-9]*)#', $tok->text, $all, PREG_SET_ORDER) > 0) {
                foreach ($all as $m) {
                    if ($this->index->isService($m[1])) {
                        $findings[] = $make($i, $m[1] . '.' . ($m[2] === '' ? '*' : $m[2]), null, 'raw');
                    }
                }
                continue;
            }
            if ($tok->is(T_ENCAPSED_AND_WHITESPACE) && ($kind = self::authFromString($tok->text)) !== null) {
                $auth[] = ['kind' => $kind, 'line' => $tok->line, 'snippet' => trim($tok->text)];
                if ($kind !== 'service_key') {
                    $endpoints[] = $tok->line;
                }
                continue;
            }

            // String literals: raw "Service.method" names and endpoint URLs.
            if ($tok->is(T_CONSTANT_ENCAPSED_STRING)) {
                $value = self::literal($tok->text);
                if (preg_match(self::RAW_METHOD, $value, $m) === 1 && $this->index->isService($m[1])) {
                    $table = str_starts_with($value, 'DataService.') ? $this->tableIn($i + 1, $this->enclosingEnd($i)) : null;
                    $findings[] = $make($i, $value, $table, 'raw');
                    continue;
                }
                $kind = self::authFromString($value);
                if ($kind !== null) {
                    $auth[] = ['kind' => $kind, 'line' => $tok->line, 'snippet' => $value];
                    if ($kind !== 'service_key') {
                        $endpoints[] = $tok->line;
                    }
                }
                continue;
            }

            // novaksolutions: Infusionsoft_DataService::query(...)
            if ($tok->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && preg_match('/^\\\\?Infusionsoft_(\w+Service)(?:Base)?$/', $tok->text, $m) === 1
                && $this->is($i + 1, T_DOUBLE_COLON) && $this->is($i + 2, T_STRING) && $this->text($i + 3) === '(') {
                $resolved = $this->index->novakMethod($m[1], $this->t[$i + 2]->text);
                $close = $this->closeParen($i + 3);
                for ($j = $i + 3; $j <= $close; $j++) {
                    $consumed[$j] = true;
                }
                if ($resolved !== null) {
                    [$method, $table] = $resolved;
                    if ($table === null && str_starts_with($method, 'DataService.')) {
                        $table = $this->tableIn($i + 3, $close);
                    }
                    $findings[] = $make($i + 2, $method, $table, 'novak');
                }
                $i += 2;
                continue;
            }
            if ($tok->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && preg_match('/^\\\\?Infusionsoft_App(Pool)?$/', $tok->text) === 1) {
                $auth[] = ['kind' => 'api_key', 'line' => $tok->line, 'snippet' => $tok->text];
            }

            // novaksolutions table objects: new Infusionsoft_Contact($id) -> DataService.load, new Infusionsoft_Contact() -> add
            if ($tok->is(T_NEW) && !isset($consumed[$i]) && $this->is($i + 1, [T_STRING, T_NAME_FULLY_QUALIFIED])
                && preg_match('/^\\\\?Infusionsoft_(\w+)$/', $this->t[$i + 1]->text, $m) === 1
                && ($table = $this->index->table($m[1])) !== null && $sdkReason === null) {
                $hasArgs = $this->text($i + 2) === '(' && $this->text($i + 3) !== ')';
                $findings[] = $make($i + 1, $hasArgs ? 'DataService.load' : 'DataService.add', $table, 'novak-object');
                continue;
            }

            // infusionsoft/php-sdk magic property: $infusionsoft->data->query(...) (Infusionsoft::__get calls the accessor)
            if ($tok->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && $this->is($i + 1, T_STRING)
                && isset(MethodIndex::PHP_SDK_ACCESSORS[$this->t[$i + 1]->text]) && !MethodIndex::PHP_SDK_ACCESSORS[$this->t[$i + 1]->text][1]
                && $this->is($i + 2, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && $this->is($i + 3, T_STRING) && $this->text($i + 4) === '(') {
                $class = MethodIndex::PHP_SDK_ACCESSORS[$this->t[$i + 1]->text][0];
                $method = $this->index->phpSdkMethod($class, $this->t[$i + 3]->text);
                if ($method !== null) {
                    $table = $class === 'DataService' ? $this->tableIn($i + 4, $this->closeParen($i + 4)) : null;
                    $candidates[] = [$make($i + 3, $method, $table, 'php-sdk'), 'php-sdk'];
                    $i += 2;
                    continue;
                }
            }

            $static = $tok->is(T_DOUBLE_COLON) && $this->is($i + 1, T_STRING) && isset(MethodIndex::PHP_SDK_ACCESSORS[$this->t[$i + 1]->text]);
            if ((!$static && !$tok->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) || !$this->is($i + 1, T_STRING) || $this->text($i + 2) !== '(') {
                continue;
            }
            $name = $this->t[$i + 1]->text;
            $open = $i + 2;
            $close = $this->closeParen($open);
            $lower = strtolower($name);
            if (isset(self::AUTH_CALLS[$lower])) {
                $auth[] = ['kind' => self::AUTH_CALLS[$lower], 'line' => $this->t[$i + 1]->line, 'snippet' => $name . '()'];
                if ($lower === 'cfgcon') {
                    $evidence['isdk'] = true;
                }
            }

            // infusionsoft/php-sdk accessor: ->data(), ->contacts('xml'), ...
            if (isset(MethodIndex::PHP_SDK_ACCESSORS[$name])) {
                [$class, $needsXml] = MethodIndex::PHP_SDK_ACCESSORS[$name];
                $isXml = $close === $open + 2 && $this->is($open + 1, T_CONSTANT_ENCAPSED_STRING) && strtolower(self::literal($this->t[$open + 1]->text)) === 'xml';
                $isEmpty = $close === $open + 1;
                if ($isXml || (!$needsXml && $isEmpty)) {
                    if ($this->is($close + 1, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && $this->is($close + 2, T_STRING) && $this->text($close + 3) === '(') {
                        $method = $this->index->phpSdkMethod($class, $this->t[$close + 2]->text);
                        if ($method !== null) {
                            $callClose = $this->closeParen($close + 3);
                            $table = $class === 'DataService' ? $this->tableIn($close + 3, $callClose) : null;
                            $candidates[] = [$make($close + 2, $method, $table, 'php-sdk'), 'php-sdk'];
                            $i = $close + 1;
                            continue;
                        }
                    } elseif ($this->text($close + 1) === ';' && ($receiver = $this->assignedReceiver($stmtStart)) !== null) {
                        $bindings[$receiver] = $class;
                    }
                }
                $i = $close;
                continue;
            }

            $receiver = $this->receiverAt($i);
            if ($receiver !== null && isset($bindings[$receiver])) {
                $method = $this->index->phpSdkMethod($bindings[$receiver], $name);
                if ($method !== null) {
                    $table = $bindings[$receiver] === 'DataService' ? $this->tableIn($open, $close) : null;
                    $candidates[] = [$make($i + 1, $method, $table, 'php-sdk'), 'php-sdk'];
                    continue;
                }
            }

            $method = $this->index->isdkMethod($name);
            if ($method !== null && preg_match(self::ISDK_DISTINCTIVE, $name) !== 1) {
                $sdkReceiver = ($receiver !== null && (isset($isdkVars[$receiver]) || stripos($receiver, 'sdk') !== false))
                    || stripos($this->text($i - 1), 'sdk') !== false;
                if (!$sdkReceiver && (in_array($lower, self::ISDK_BUILTIN_CLASH, true) || !$fileMentionsIsdk)) {
                    $method = null;
                }
            }
            $requires = 'isdk';
            if ($method === null && isset($learned[$lower]) && ($fileMentionsIsdk || stripos($receiver ?? $this->text($i - 1), 'sdk') !== false)) {
                $method = $learned[$lower];
                $requires = 'bundled';
            }
            if ($method !== null) {
                $table = str_starts_with($method, 'DataService.') ? $this->tableIn($open, $close) : null;
                $candidates[] = [$make($i + 1, $method, $table, $requires === 'isdk' ? 'isdk' : 'bundled'), $requires];
            }
        }

        if ($sdkReason !== null && preg_match('/^(class |namespace )?(iSDK)/i', $sdkReason) === 1) {
            $evidence['isdk'] = true;
        }

        if ($sdkReason !== null) {
            $evidence['bundled'] = true;
        }

        return new FileResult(
            $relativePath, $sdkReason === null ? 'app' : 'sdk', $sdkReason, $findings, $candidates, $evidence, $auth, $endpoints,
            $sdkReason !== null && strcasecmp($sdkReason, 'class iSDK') === 0 ? $this->wrapperAliases() : [],
        );
    }

    /**
     * Methods of a bundled client that wrap exactly one XML-RPC call: function name => "Service.method" literal in its body.
     *
     * @return array<string, string>
     */
    private function wrapperAliases(): array
    {
        $aliases = [];
        $n = count($this->t);
        for ($k = 0; $k < $n; $k++) {
            if (!$this->t[$k]->is(T_FUNCTION) || !$this->is($k + 1, T_STRING)) {
                continue;
            }
            $name = strtolower($this->t[$k + 1]->text);
            $body = $k + 2;
            while ($body < $n && $this->t[$body]->text !== '{' && $this->t[$body]->text !== ';') {
                $body++;
            }
            if ($body >= $n || $this->t[$body]->text === ';') {
                continue;
            }
            $depth = 0;
            $found = [];
            for ($j = $body; $j < $n; $j++) {
                $x = $this->t[$j]->text;
                if ($x === '{') {
                    $depth++;
                } elseif ($x === '}' && --$depth === 0) {
                    break;
                } elseif ($this->t[$j]->is(T_CONSTANT_ENCAPSED_STRING) && preg_match(self::RAW_METHOD, self::literal($x), $m) === 1 && $this->index->isService($m[1])) {
                    $found[$m[0]] = true;
                }
            }
            if (count($found) === 1) {
                $aliases[$name] = (string) array_key_first($found);
            }
        }
        return $aliases;
    }

    /** Why this file is part of an XML-RPC client library (class or namespace it declares), or null for app code. */
    private function sdkReason(): ?string
    {
        foreach ($this->t as $k => $tok) {
            if ($tok->is(T_CLASS) && !$this->is($k - 1, [T_DOUBLE_COLON, T_NEW]) && $this->is($k + 1, T_STRING)) {
                $name = $this->t[$k + 1]->text;
                // novaksolutions ships one class per legacy table too (Infusionsoft_Contact, Infusionsoft_RecurringOrder, ...)
                if (preg_match(self::SDK_CLASS, $name) === 1
                    || (preg_match('/^Infusionsoft_(\w+)$/', $name, $m) === 1 && $this->index->table($m[1]) !== null)) {
                    return 'class ' . $name;
                }
            }
            if ($tok->is(T_NAMESPACE) && $this->is($k + 1, [T_STRING, T_NAME_QUALIFIED])
                && preg_match(self::SDK_NAMESPACE, $this->t[$k + 1]->text) === 1) {
                return 'namespace ' . $this->t[$k + 1]->text;
            }
        }
        return null;
    }

    private static function authFromString(string $value): ?string
    {
        $v = strtolower($value);
        return match (true) {
            str_contains($v, 'crm/xmlrpc') => 'oauth',
            str_contains($v, 'infusionsoft.com/api/xmlrpc') || str_contains($v, 'infusionsoft.com:443/api/xmlrpc') => 'api_key',
            str_contains($v, 'x-keap-api-key') => 'service_key',
            default => null,
        };
    }

    private function statementStart(int $at): int
    {
        for ($j = $at - 1; $j >= 0; $j--) {
            if (in_array($this->t[$j]->text, [';', '{', '}'], true)) {
                return $j + 1;
            }
        }
        return 0;
    }

    /** "$var" or "$this->prop" when the statement starting at $start is "$var = ..." / "$this->prop = ...". */
    private function assignedReceiver(int $start): ?string
    {
        if ($this->is($start, T_VARIABLE) && $this->text($start + 1) === '=') {
            return $this->t[$start]->text;
        }
        if ($this->is($start, T_VARIABLE) && $this->is($start + 1, T_OBJECT_OPERATOR) && $this->is($start + 2, T_STRING) && $this->text($start + 3) === '=') {
            return $this->t[$start]->text . '->' . $this->t[$start + 2]->text;
        }
        return null;
    }

    /** Receiver of the "->" at $arrow: "$var" or "$this->prop". */
    private function receiverAt(int $arrow): ?string
    {
        if ($this->is($arrow - 1, T_VARIABLE)) {
            return $this->t[$arrow - 1]->text;
        }
        if ($this->is($arrow - 1, T_STRING) && $this->is($arrow - 2, T_OBJECT_OPERATOR) && $this->is($arrow - 3, T_VARIABLE)) {
            return $this->t[$arrow - 3]->text . '->' . $this->t[$arrow - 1]->text;
        }
        return null;
    }

    /** First legacy table named in tokens ($from, $to): a string literal or an Infusionsoft_<Table> class. */
    private function tableIn(int $from, int $to): ?string
    {
        for ($j = $from + 1; $j < $to && $j < count($this->t); $j++) {
            $tok = $this->t[$j];
            if ($tok->is(T_CONSTANT_ENCAPSED_STRING) && ($table = $this->index->table(self::literal($tok->text))) !== null) {
                return $table;
            }
            if ($tok->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && preg_match('/^\\\\?Infusionsoft_(\w+)$/', $tok->text, $m) === 1
                && ($table = $this->index->table($m[1])) !== null) {
                return $table;
            }
        }
        return null;
    }

    /** Index of the token that closes the call/array enclosing $at (or the statement end), max 200 tokens. */
    private function enclosingEnd(int $at): int
    {
        $depth = 0;
        $n = count($this->t);
        for ($j = $at + 1; $j < $n && $j < $at + 200; $j++) {
            $x = $this->t[$j]->text;
            if ($x === '(' || $x === '[' || $x === '{') {
                $depth++;
            } elseif ($x === ')' || $x === ']' || $x === '}') {
                if (--$depth < 0) {
                    return $j;
                }
            } elseif ($x === ';' && $depth <= 0) {
                return $j;
            }
        }
        return min($n, $at + 200);
    }

    private function closeParen(int $open): int
    {
        $depth = 0;
        $n = count($this->t);
        for ($j = $open; $j < $n; $j++) {
            $x = $this->t[$j]->text;
            if ($x === '(') {
                $depth++;
            } elseif ($x === ')' && --$depth === 0) {
                return $j;
            }
        }
        return $n - 1;
    }

    /** @param int|list<int> $kind */
    private function is(int $k, int|array $kind): bool
    {
        return isset($this->t[$k]) && $this->t[$k]->is($kind);
    }

    private function text(int $k): string
    {
        return isset($this->t[$k]) ? $this->t[$k]->text : '';
    }

    private static function literal(string $token): string
    {
        $body = substr($token, 1, -1);
        return $token[0] === '"' ? stripcslashes($body) : str_replace(["\\'", '\\\\'], ["'", '\\'], $body);
    }
}
