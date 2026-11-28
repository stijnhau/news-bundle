<?php

declare(strict_types=1);

namespace Stijnhau\NewsBundle\Tests\App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Stijnhau\NewsBundle\Model\AbstractNewsPost;

#[ORM\Entity]
class NewsPost extends AbstractNewsPost
{
}
