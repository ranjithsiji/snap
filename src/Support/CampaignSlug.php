<?php

declare(strict_types=1);

namespace JuryTool\Support;

use Doctrine\ORM\EntityManagerInterface;
use JuryTool\Domain\Entity\Campaign;

/**
 * The slug is a campaign's address in the UI: /campaigns/wle-2026.
 *
 * The API accepts it anywhere a campaign id is accepted, so links built
 * before slugs were in URLs (/campaigns/12) keep working.
 */
final class CampaignSlug
{
    private const MAX_LENGTH = 128;

    /** Looks a campaign up by slug, falling back to its numeric id. */
    public static function find(EntityManagerInterface $em, string|int $key): ?Campaign
    {
        $repo = $em->getRepository(Campaign::class);
        $key = (string) $key;

        // Slug first: a slug can never be all digits (see validate()), so
        // a numeric key is unambiguously an id unless an old row predates
        // that rule, in which case the slug the UI links to should win.
        $campaign = $repo->findOneBy(['slug' => $key]);

        if ($campaign === null && ctype_digit($key)) {
            $campaign = $repo->find((int) $key);
        }

        return $campaign;
    }

    /** A slug derived from the name, e.g. "Wiki Loves Earth 2026" → "wiki-loves-earth-2026". */
    public static function fromName(string $name): string
    {
        $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($name))) ?? '';
        $slug = trim(substr(trim($slug, '-'), 0, self::MAX_LENGTH - 10), '-');

        if ($slug === '') {
            return 'campaign';
        }

        // All digits would read as an id.
        return ctype_digit($slug) ? "campaign-$slug" : $slug;
    }

    /** Checks a slug someone typed, returning it normalized to lower case. */
    public static function validate(string $slug): string
    {
        $slug = strtolower(trim($slug));

        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
            throw DomainException::badRequest(
                'The URL name may only contain lowercase letters, digits and single hyphens, '
                . 'and cannot start or end with a hyphen.',
            );
        }

        if (strlen($slug) > self::MAX_LENGTH) {
            throw DomainException::badRequest('The URL name is too long (128 characters at most).');
        }

        if (ctype_digit($slug)) {
            throw DomainException::badRequest('The URL name cannot be only digits.');
        }

        return $slug;
    }

    /** Whether another campaign already uses this slug. */
    public static function isTaken(EntityManagerInterface $em, string $slug, ?Campaign $except = null): bool
    {
        $other = $em->getRepository(Campaign::class)->findOneBy(['slug' => $slug]);

        return $other !== null && $other !== $except;
    }

    /** The name-derived slug, suffixed -2, -3… until no campaign uses it. */
    public static function unique(EntityManagerInterface $em, string $name): string
    {
        $base = self::fromName($name);
        $slug = $base;

        for ($n = 2; self::isTaken($em, $slug); $n++) {
            $slug = "$base-$n";
        }

        return $slug;
    }
}
