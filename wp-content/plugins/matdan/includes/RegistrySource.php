<?php
namespace Matdan;

defined('ABSPATH') || exit;

/**
 * Source of truth for "is this NID real and who does it belong to".
 *
 * There is no public API for the national registry, so the default checks a
 * voter roll imported by the election office. When official access is granted,
 * return a replacement from the filter:
 *   add_filter('matdan_registry', fn () => new My_Donidcr_Registry());
 */
interface RegistrySource
{
    /** @return array{name:string,constituency:string}|null null when NID and date of birth do not match */
    public function lookup(string $nid, string $dob): ?array;
}
