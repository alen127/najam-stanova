<?php

declare(strict_types=1);

namespace App\Later\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class User
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    public function __construct(
        #[ORM\Column(unique: true)]
        public private(set) string $email,
    ) {
    }
}
