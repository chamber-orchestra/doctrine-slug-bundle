<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Fixtures\Entity;

use ChamberOrchestra\DoctrineSlugBundle\Mapping\Attribute\Slug;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class PostComposite
{
    public function __construct(
        #[ORM\Id, ORM\Column(type: 'string')]
        public string $tenant,
        #[ORM\Id, ORM\Column(type: 'integer')]
        public int $sequence,
        #[ORM\Column(type: 'string')]
        public string $name,
        #[ORM\Column(type: 'string', unique: true), Slug(source: 'name', update: true)]
        public string $slug = '',
    ) {
    }
}
