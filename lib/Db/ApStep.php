<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NachweisCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Work step under a work package (FM-05). Soft gate: editable always;
 * readiness warns `ap_steps_missing` only from state=active. The done
 * toggle is intentionally audit-free.
 *
 * @method int getApId()
 * @method void setApId(int $v)
 * @method string getTitle()
 * @method void setTitle(string $v)
 * @method string|null getText()
 * @method void setText(string|null $v)
 * @method int getSort()
 * @method void setSort(int $v)
 * @method bool getDone()
 * @method void setDone(bool $v)
 * @method \DateTime|null getCreatedAt()
 * @method void setCreatedAt(\DateTime|null $v)
 * @method \DateTime|null getUpdatedAt()
 * @method void setUpdatedAt(\DateTime|null $v)
 */
class ApStep extends Entity
{
	protected int $apId = 0;
	protected string $title = '';
	protected ?string $text = null;
	protected int $sort = 0;
	protected bool $done = false;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('apId', 'integer');
		$this->addType('title', 'string');
		$this->addType('text', 'string');
		$this->addType('sort', 'integer');
		$this->addType('done', 'boolean');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
