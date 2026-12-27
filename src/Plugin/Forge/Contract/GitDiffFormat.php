<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// How git is asked for a diff a reviewer reads: the change's whole diff, a re-review's delta and a landed change alike, because a reviewer and what reads the diff after it (BinaryFiles, the docs part) know only this one form.
final readonly class GitDiffFormat
{
    // Every file is text to git, because an attribute or git's guess from the first bytes would decide what is binary, which BinaryFiles decides from all the bytes of both blobs; submodules are never ignored, because diff.ignoreSubmodules would hide a changed submodule commit.
    public const array OPTIONS = ['--no-color', '--no-ext-diff', '--no-textconv', '--text', '--no-renames', '--ignore-submodules=none'];

    // The whole command up to the two commits. Names quoted, because a name that is not ASCII is then written in escapes, so a file's header is UTF-8 whatever bytes its name holds; fixed prefixes, because diff.noprefix, diff.srcPrefix or diff.dstPrefix would change the headers the docs part of the diff is cut by.
    public const array PATCH = ['-c', 'core.quotePath=true', 'diff', '--full-index', '--src-prefix=a/', '--dst-prefix=b/', ...self::OPTIONS];
}
