<?php

declare(strict_types=1);

namespace Ork\ApiSpec;

use OpenApi\Analysers\AttributeAnnotationFactory;
use OpenApi\Analysers\ReflectionAnalyser;
use OpenApi\Analysers\TokenScanner;
use OpenApi\Analysis;
use OpenApi\Annotations as OA;
use OpenApi\Generator;
use OpenApi\Processors\DocBlockDescriptions;
use OpenApi\Processors\OperationId;
use Psr\Log\AbstractLogger;

/**
 * Build-time only: runs swagger-php over the v2 sources and returns the raw
 * document plus the handler of every operation, taken from the source context
 * of the attribute (class and method it is attached to).
 *
 * Deliberate pipeline changes:
 * - attributes only (no docblock annotations), and DocBlockDescriptions is
 *   removed, so a missing summary/description is never filled from a comment;
 * - OperationId is removed, so a missing operationId is a build error rather
 *   than a generated hash;
 * - every declared tag is kept, used or not (swagger-php drops unused ones);
 * - a final processor keeps sibling keywords of a schema `$ref` (swagger-php
 *   keeps only summary/description there, which would drop `x-ork-visibility`).
 *   The ref travels as `x-ork-ref` through serialisation and is restored here.
 */
final class Scanner
{
    public const OPENAPI_VERSION = '3.1.0';
    public const METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    /** @var list<string> */
    private array $sources;

    /** @param list<string> $sources files or directories to scan */
    public function __construct(array $sources)
    {
        $this->sources = $sources;
    }

    /** @return list<string> every *.php file under the sources, absolute, in a stable order */
    public function files(): array
    {
        $files = [];
        foreach ($this->sources as $source) {
            $real = realpath($source);
            if ($real === false) {
                throw new BuildError("source not found: $source");
            }
            if (is_file($real)) {
                $files[$real] = true;
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->isFile() && substr($file->getFilename(), -4) === '.php') {
                    $files[$file->getPathname()] = true;
                }
            }
        }
        $files = array_keys($files);
        usort($files, 'strcmp');
        return $files;
    }

    /**
     * @return array{spec: \stdClass, handlers: array<string, array{0: string, 1: string}>}
     * @throws BuildError
     */
    public function scan(): array
    {
        $files = $this->files();
        $tokens = new TokenScanner();
        foreach ($files as $file) {
            foreach (array_keys($tokens->scanFile($file)) as $fqdn) {
                // Autoload when possible (the runtime autoloader uses require, not require_once).
                if (!class_exists($fqdn) && !interface_exists($fqdn) && !trait_exists($fqdn) && !enum_exists($fqdn)) {
                    require_once $file;
                }
            }
        }

        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $problems = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if (in_array($level, ['debug', 'info'], true)) {
                    return;
                }
                $this->problems[] = (string) $message;
            }
        };

        $generator = new Generator($logger);
        $generator->setAnalyser(new ReflectionAnalyser([new AttributeAnnotationFactory()]));
        $generator->setVersion(self::OPENAPI_VERSION);
        // Keep every declared tag (OpenApi.php declares the full family list before any operation uses it).
        $generator->setConfig(['augmentTags.whitelist' => ['*']]);
        $generator->withProcessorPipeline(static function ($pipeline): void {
            $pipeline->remove(DocBlockDescriptions::class);
            $pipeline->remove(OperationId::class);
            $pipeline->add(static function (Analysis $analysis): void {
                self::keepRefSiblings($analysis);
            });
        });

        $openapi = $generator->generate($files, null, true);

        $problems = [];
        foreach ($logger->problems as $message) {
            // Envelope components are synthesised by the SpecWriter after the scan.
            if (preg_match('/\$ref "#\/components\/schemas\/[A-Za-z0-9]+Envelope" not found/', $message) === 1) {
                continue;
            }
            $problems[] = $message;
        }
        if ($openapi === null) {
            $problems[] = 'swagger-php produced no document (no #[OA\\OpenApi]/#[OA\\Info] found)';
        }
        if ($problems !== []) {
            throw new BuildError("swagger-php reported:\n  - " . implode("\n  - ", $problems));
        }

        $handlers = $this->handlers($openapi);
        $json = $openapi->toJson(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        $spec = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        $spec = self::restoreRefs($spec);
        return ['spec' => $spec, 'handlers' => $handlers];
    }

    /** Pipeline step: carry a schema `$ref` that has extensions through serialisation as x-ork-ref. */
    public static function keepRefSiblings(Analysis $analysis): void
    {
        foreach ($analysis->annotations as $annotation) {
            if (!$annotation instanceof OA\Schema) {
                continue;
            }
            if (Generator::isDefault($annotation->ref) || !is_string($annotation->ref)) {
                continue;
            }
            if (Generator::isDefault($annotation->x) || !is_array($annotation->x) || $annotation->x === []) {
                continue;
            }
            if ($annotation->nullable === true) {
                continue; // swagger-php renders oneOf; the SchemaCompiler rejects it with a clear message
            }
            $annotation->x = ['ork-ref' => $annotation->ref] + $annotation->x;
            $annotation->ref = Generator::UNDEFINED;
        }
    }

    /** @return array<string, array{0: string, 1: string}> operationId => [class, method] */
    private function handlers(OA\OpenApi $openapi): array
    {
        $handlers = [];
        if (Generator::isDefault($openapi->paths)) {
            return [];
        }
        foreach ($openapi->paths as $pathItem) {
            foreach (self::METHODS as $method) {
                $op = $pathItem->{$method};
                if (Generator::isDefault($op) || !$op instanceof OA\Operation) {
                    continue;
                }
                $where = strtoupper($method) . ' ' . $pathItem->path;
                if (Generator::isDefault($op->operationId) || !is_string($op->operationId) || $op->operationId === '') {
                    throw new BuildError("$where has no operationId");
                }
                $ctx = $op->_context;
                $class = $ctx->class ?? null;
                $fn = $ctx->method ?? null;
                if (!is_string($class) || !is_string($fn) || $class === '' || $fn === '') {
                    throw new BuildError("$where ({$op->operationId}) is not attached to a class method, so it has no handler");
                }
                $fqcn = ltrim($ctx->fullyQualifiedName($class), '\\');
                if (isset($handlers[$op->operationId])) {
                    throw new BuildError("duplicate operationId {$op->operationId}");
                }
                $handlers[$op->operationId] = [$fqcn, $fn];
            }
        }
        return $handlers;
    }

    /** Turns {"x-ork-ref": R, ...} back into {"$ref": R, ...} everywhere in the tree. */
    public static function restoreRefs(mixed $node): mixed
    {
        if (is_array($node)) {
            foreach ($node as $k => $v) {
                $node[$k] = self::restoreRefs($v);
            }
            return $node;
        }
        if (!$node instanceof \stdClass) {
            return $node;
        }
        $out = new \stdClass();
        if (property_exists($node, 'x-ork-ref')) {
            $out->{'$ref'} = $node->{'x-ork-ref'};
        }
        foreach (get_object_vars($node) as $k => $v) {
            if ($k === 'x-ork-ref') {
                continue;
            }
            $out->{$k} = self::restoreRefs($v);
        }
        return $out;
    }
}
