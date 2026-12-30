<?php
namespace Matdan;

defined('ABSPATH') || exit;

/** An expected failure whose message is safe to show to the user. */
final class Problem extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400, public readonly string $slug = 'invalid')
    {
        parent::__construct($message);
    }
}
