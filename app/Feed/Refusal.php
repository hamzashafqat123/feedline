<?php

declare(strict_types=1);

namespace App\Feed;

use RuntimeException;

/** A request that makes no sense, such as a post by a user who does not exist. */
final class Refusal extends RuntimeException
{
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function unknownUser(int $id): self
    {
        return new self('unknown-user', "There is no user {$id}.");
    }

    public static function unknownPost(int $id): self
    {
        return new self('unknown-post', "There is no post {$id}, or it was deleted.");
    }

    public static function selfFollow(): self
    {
        return new self('self-follow', 'Users cannot follow themselves.');
    }
}
