<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A collective on a Nextcloud instance, which holds any number of static sites.
 * collective_id is only unique within one instance, so the pair of both ids identifies the collective.
 * publish creates an entry with the first site of a collective and never removes it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'collective')]
final class Collective
{
    /**
     * @param string $nextcloudInstanceId The random id the Nextcloud instance chose on its first setup,
     *                                    at most StaticSiteRequestValidator::MAX_NEXTCLOUD_INSTANCE_ID_LENGTH long.
     * @param string $collectiveId The collective's id on that instance, as a string,
     *                             at most StaticSiteRequestValidator::MAX_COLLECTIVE_ID_LENGTH long.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 64)]
        public private(set) string $nextcloudInstanceId,
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        public private(set) string $collectiveId,
    ) {
    }
}
