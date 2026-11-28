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
    // Because parsing without PARSE_CONSTANT still refuses a !php/const mapping key, each tag that starts a node (at a line start, after "[", "{" or ",", or after ":", "-" or "?" and a blank) is read as the plain string it is written as. A quoted scalar that starts a node is matched whole and kept, so tag text inside it, also after a ":" or ",", stays text.
    private const string NODE_START = '#(?:^|(?<=[\[{,])|(?<=[:\-?])(?=[ \t]))([ \t]*)(\'(?:[^\']|\'\')*\'|"(?:[^"\\\\]|\\\\.)*"|!php/(?:const|enum)[ \t]+[\w\\\\]+(?:::\w+)?(?:->\w+)?)#m';

    public function read(Workspace $workspace, string $file): ConfigFile
    {
        $path = $workspace->root.'/'.$file;

        // Because a link may point anywhere on the machine, a file that resolves outside the checkout is never read, so no diagnostic can show its contents.
        if (!$this->isInside($workspace, $path)) {
            return ConfigFile::unread($file, $file.': points outside the checkout, so the routes and commands it registers are not read; keep config files inside the repository');
        }

        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if (false === $contents) {
            return ConfigFile::unread($file, $file.': not readable, so the routes and commands it registers cannot be read');
        }

        return 'php' === pathinfo($file, PATHINFO_EXTENSION) ? $this->readPhp($file, $contents) : $this->readYaml($file, $contents);
    }

    // A file that does not resolve at all counts as inside, because reading it then reports it as not readable.
    private function isInside(Workspace $workspace, string $path): bool
    {
        $resolved = realpath($path);
        $root = realpath($workspace->root);

        return false === $resolved || (false !== $root && str_starts_with($resolved, rtrim($root, '/').'/'));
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
            $parsed = Yaml::parse($this->withConstantTagsAsText($yaml), Yaml::PARSE_CUSTOM_TAGS);
        } catch (ParseException $exception) {
            return ConfigFile::unread($file, $file.': not valid YAML, so the routes and commands it registers cannot be read: '.$exception->getMessage());
        }

        return ConfigFile::ofYaml($file, is_array($parsed) ? $parsed : []);
    }

    private function withConstantTagsAsText(string $yaml): string
    {
        return (string) preg_replace_callback(self::NODE_START, static fn (array $node): string => str_starts_with($node[2], '!') ? $node[1]."'".$node[2]."'" : $node[0], $yaml);
    }
}
