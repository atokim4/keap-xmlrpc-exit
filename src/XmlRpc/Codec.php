<?php

declare(strict_types=1);

namespace KeapExit\XmlRpc;

/**
 * XML-RPC encoder/decoder (http://xmlrpc.com/spec.md) with the conventions Keap used:
 * dateTime.iso8601 as "20261220T10:00:00", <nil/> for null, Base64 for files.
 * Untrusted input: DOCTYPE is refused, no network access, no entity expansion.
 */
final class Codec
{
    private const MAX_DEPTH = 64;

    /**
     * @param list<mixed> $params
     */
    public function encodeCall(string $method, array $params): string
    {
        if (preg_match('/^[A-Za-z0-9_.:\/]+$/', $method) !== 1) {
            throw new \InvalidArgumentException('Invalid XML-RPC method name: ' . $method);
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n<methodCall><methodName>" . $method . '</methodName><params>';
        foreach ($params as $param) {
            $xml .= '<param>' . $this->encodeValue($param, 0) . '</param>';
        }
        return $xml . "</params></methodCall>\n";
    }

    public function encodeResponse(mixed $value): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n<methodResponse><params><param>" . $this->encodeValue($value, 0) . "</param></params></methodResponse>\n";
    }

    public function encodeFault(int $code, string $message): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n<methodResponse><fault>"
            . $this->encodeValue(['faultCode' => $code, 'faultString' => $message], 0) . "</fault></methodResponse>\n";
    }

    /**
     * @return array{string, list<mixed>}
     */
    public function decodeCall(string $xml): array
    {
        $root = $this->load($xml, 'methodCall');
        $name = $this->child($root, 'methodName');
        if ($name === null || trim($name->textContent) === '') {
            throw new \UnexpectedValueException('methodCall without methodName');
        }
        $params = [];
        $paramsNode = $this->child($root, 'params');
        if ($paramsNode !== null) {
            foreach ($this->children($paramsNode, 'param') as $param) {
                $value = $this->child($param, 'value');
                if ($value === null) {
                    throw new \UnexpectedValueException('<param> without <value>');
                }
                $params[] = $this->decodeValue($value, 0);
            }
        }
        return [trim($name->textContent), $params];
    }

    /**
     * @throws Fault when the response is a <fault>
     */
    public function decodeResponse(string $xml): mixed
    {
        $root = $this->load($xml, 'methodResponse');
        $fault = $this->child($root, 'fault');
        if ($fault !== null) {
            $value = $this->child($fault, 'value');
            $struct = $value === null ? null : $this->decodeValue($value, 0);
            if (!is_array($struct)) {
                throw new \UnexpectedValueException('Malformed <fault>');
            }
            $code = $struct['faultCode'] ?? 0;
            $string = $struct['faultString'] ?? '';
            throw new Fault(is_int($code) ? $code : 0, is_string($string) ? $string : '');
        }
        $params = $this->child($root, 'params');
        $param = $params === null ? null : $this->child($params, 'param');
        $value = $param === null ? null : $this->child($param, 'value');
        if ($value === null) {
            throw new \UnexpectedValueException('methodResponse without a value');
        }
        return $this->decodeValue($value, 0);
    }

    private function encodeValue(mixed $value, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            throw new \InvalidArgumentException('Value nested too deeply');
        }
        return '<value>' . match (true) {
            $value === null => '<nil/>',
            is_bool($value) => '<boolean>' . ($value ? '1' : '0') . '</boolean>',
            is_int($value) => ($value >= -2147483648 && $value <= 2147483647 ? '<int>' . $value . '</int>' : '<i8>' . $value . '</i8>'),
            is_float($value) => '<double>' . $this->double($value) . '</double>',
            is_string($value) => '<string>' . htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</string>',
            $value instanceof \DateTimeInterface => '<dateTime.iso8601>' . $value->format('Ymd\TH:i:s') . '</dateTime.iso8601>',
            $value instanceof Base64 => '<base64>' . base64_encode($value->bytes) . '</base64>',
            is_array($value) && array_is_list($value) => '<array><data>' . implode('', array_map(fn (mixed $v): string => $this->encodeValue($v, $depth + 1), $value)) . '</data></array>',
            is_array($value) => $this->encodeStruct($value, $depth),
            default => throw new \InvalidArgumentException('Cannot encode ' . get_debug_type($value) . ' as XML-RPC'),
        } . '</value>';
    }

    /**
     * @param array<mixed> $struct
     */
    private function encodeStruct(array $struct, int $depth): string
    {
        $xml = '<struct>';
        foreach ($struct as $key => $member) {
            $xml .= '<member><name>' . htmlspecialchars((string) $key, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</name>' . $this->encodeValue($member, $depth + 1) . '</member>';
        }
        return $xml . '</struct>';
    }

    private function double(float $value): string
    {
        if (!is_finite($value)) {
            throw new \InvalidArgumentException('XML-RPC doubles must be finite');
        }
        $text = rtrim(rtrim(sprintf('%.15F', $value), '0'), '.');
        $short = (string) $value;
        return preg_match('/^-?\d+(\.\d+)?$/', $short) === 1 ? $short : $text;
    }

    private function decodeValue(\DOMElement $value, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new \UnexpectedValueException('Value nested too deeply');
        }
        $typed = null;
        foreach ($value->childNodes as $node) {
            if ($node instanceof \DOMElement) {
                $typed = $node;
                break;
            }
        }
        if ($typed === null) {
            return $value->textContent; // untyped <value> is a string
        }
        $text = $typed->textContent;
        return match ($typed->localName) {
            'int', 'i4', 'i8' => $this->int($text),
            'boolean' => match (trim($text)) {
                '1' => true,
                '0' => false,
                default => throw new \UnexpectedValueException('Invalid boolean ' . $text),
            },
            'double' => is_numeric(trim($text)) ? (float) trim($text) : throw new \UnexpectedValueException('Invalid double ' . $text),
            'string' => $text,
            'nil' => null,
            'dateTime.iso8601' => $this->dateTime($text),
            'base64' => new Base64((string) base64_decode(preg_replace('/\s+/', '', $text) ?? '', true)),
            'array' => $this->decodeArray($typed, $depth),
            'struct' => $this->decodeStruct($typed, $depth),
            default => throw new \UnexpectedValueException('Unknown XML-RPC type <' . $typed->localName . '>'),
        };
    }

    /**
     * @return list<mixed>
     */
    private function decodeArray(\DOMElement $array, int $depth): array
    {
        $data = $this->child($array, 'data');
        if ($data === null) {
            throw new \UnexpectedValueException('<array> without <data>');
        }
        $out = [];
        foreach ($this->children($data, 'value') as $item) {
            $out[] = $this->decodeValue($item, $depth + 1);
        }
        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeStruct(\DOMElement $struct, int $depth): array
    {
        $out = [];
        foreach ($this->children($struct, 'member') as $member) {
            $name = $this->child($member, 'name');
            $value = $this->child($member, 'value');
            if ($name === null || $value === null) {
                throw new \UnexpectedValueException('<member> needs <name> and <value>');
            }
            $out[$name->textContent] = $this->decodeValue($value, $depth + 1);
        }
        return $out;
    }

    private function int(string $text): int
    {
        $text = trim($text);
        if (preg_match('/^[+-]?\d+$/', $text) !== 1) {
            throw new \UnexpectedValueException('Invalid int ' . $text);
        }
        return (int) $text;
    }

    private function dateTime(string $text): \DateTimeImmutable
    {
        $text = trim($text);
        foreach (['Ymd\TH:i:s', 'Y-m-d\TH:i:s', 'Ymd\TH:i:sP', 'Y-m-d\TH:i:sP'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat('!' . $format, $text);
            if ($parsed !== false) {
                return $parsed;
            }
        }
        throw new \UnexpectedValueException('Invalid dateTime.iso8601 ' . $text);
    }

    private function load(string $xml, string $rootName): \DOMElement
    {
        if (preg_match('/<!DOCTYPE/i', $xml) === 1) {
            throw new \UnexpectedValueException('DOCTYPE is not allowed in XML-RPC');
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $doc->documentElement;
        if (!$ok || $root === null || $root->localName !== $rootName) {
            throw new \UnexpectedValueException('Expected <' . $rootName . '> document');
        }
        return $root;
    }

    private function child(\DOMElement $parent, string $name): ?\DOMElement
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMElement && $node->localName === $name) {
                return $node;
            }
        }
        return null;
    }

    /**
     * @return list<\DOMElement>
     */
    private function children(\DOMElement $parent, string $name): array
    {
        $out = [];
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMElement && $node->localName === $name) {
                $out[] = $node;
            }
        }
        return $out;
    }
}
