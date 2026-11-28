<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use Intakt\Gates\Workspace;
use PhpParser\Error;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final readonly class ConfigFiles
{
    // Because Symfony evaluates !php/const and !php/enum, which autoloads the named class from the checked tree and runs its file, each tag is read as the plain string it is written as; the gate needs no constant's value.
    private const string CONSTANT_TAG = '#!php/(?:const|enum)[ \t]+[\w\\\\]+(?:::\w+)?(?:->\w+)?#';

    public function read(Workspace $workspace, string $file): ConfigFile
    {
        $path = $workspace->root.'/'.$file;
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if (false === $contents) {
            return ConfigFile::unread($file, $file.': not readable, so the routes and commands it registers cannot be read');
        }

        return 'php' === pathinfo($file, PATHINFO_EXTENSION) ? $this->readPhp($file, $contents) : $this->readYaml($file, $contents);
    }

    private function readPhp(string $file, string $code): ConfigFile
    {
        try {
            $statements = new ParserFactory()->createForHostVersion()->parse($code) ?? [];
        } catch (Error $error) {
            return ConfigFile::unread($file, $file.': not valid PHP, so the routes and commands it registers cannot be read: '.$error->getMessage());
        }

        // Because a class is written through its import, its alias or a group import, only the resolved name says which class it is.
        return ConfigFile::ofPhp($file, new NodeTraverser(new NameResolver())->traverse($statements));
    }

    private function readYaml(string $file, string $yaml): ConfigFile
    {
        try {
            $parsed = Yaml::parse((string) preg_replace(self::CONSTANT_TAG, "'\$0'", $yaml), Yaml::PARSE_CUSTOM_TAGS);
        } catch (ParseException $exception) {
            return ConfigFile::unread($file, $file.': not valid YAML, so the routes and commands it registers cannot be read: '.$exception->getMessage());
        }

        return ConfigFile::ofYaml($file, is_array($parsed) ? $parsed : []);
    }
}
