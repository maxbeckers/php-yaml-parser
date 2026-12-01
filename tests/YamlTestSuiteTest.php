<?php

namespace MaxBeckers\YamlParser\Tests;

use MaxBeckers\YamlParser\Exception\YamlParserException;
use MaxBeckers\YamlParser\YamlParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class YamlTestSuiteTest extends TestCase
{
    private YamlParser $yamlParser;

    protected function setUp(): void
    {
        $this->yamlParser = new YamlParser();
    }

    #[DataProvider('yamlTestSuiteProvider')]
    public function testYamlTestSuite(string $testName, string $file, bool $isErrorExpected)
    {
        if ('' === $file) {
            $this->markTestSkipped('The YAML test suite is not available: ' . $testName);
        }

        if ($isErrorExpected) {
            $this->expectException(YamlParserException::class);
        }

        $data = $this->yamlParser->parseFile($file);

        if (!$isErrorExpected) {
            if (is_scalar($data)) {
                $this->assertIsScalar($data);

                return;
            }

            $this->assertInstanceOf(\ArrayObject::class, $data);
        }
    }

    public static function yamlTestSuiteProvider(): \Generator
    {
        $dataDir = dirname(__DIR__) . '/vendor/yaml/yaml-test-suite';
        if (!is_dir($dataDir)) {
            yield 'yaml-test-suite-empty' => ['YAML Test Suite Empty', '', false];

            return;
        }

        $fixtureCount = 0;
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dataDir, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getFilename() !== 'in.yaml') {
                continue;
            }

            $fixtureDirectory = $file->getPath();
            $fixture = substr($fixtureDirectory, strlen($dataDir) + 1);
            $descriptionPath = $fixtureDirectory . DIRECTORY_SEPARATOR . '===';
            $description = is_file($descriptionPath) ? file_get_contents($descriptionPath) : false;
            $testName = is_string($description) ? trim($description) : $fixture;
            ++$fixtureCount;

            yield $fixture => [
                $testName,
                $file->getPathname(),
                is_file($fixtureDirectory . DIRECTORY_SEPARATOR . 'error'),
            ];
        }

        if ($fixtureCount === 0) {
            yield 'yaml-test-suite-has-no-input-fixtures' => ['YAML Test Suite Empty', '', false];
        }
    }
}
