<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NachweisCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Project description (FM-03) — the Antragstext seeds later exports:
 * Ausgangslage, Ziele, Inhalt, Mehrwert. One row per project (UNIQUE),
 * last-writer-wins with an audit event per save; no versioning — this is
 * application text, not a fiscal document.
 *
 * @method int getProjectId()
 * @method void setProjectId(int $v)
 * @method string|null getAusgangslage()
 * @method void setAusgangslage(string|null $v)
 * @method string|null getZiele()
 * @method void setZiele(string|null $v)
 * @method string|null getInhalt()
 * @method void setInhalt(string|null $v)
 * @method string|null getMehrwert()
 * @method void setMehrwert(string|null $v)
 * @method \DateTime|null getUpdatedAt()
 * @method void setUpdatedAt(\DateTime|null $v)
 */
class ProjectDescription extends Entity
{
	protected int $projectId = 0;
	protected ?string $ausgangslage = null;
	protected ?string $ziele = null;
	protected ?string $inhalt = null;
	protected ?string $mehrwert = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('projectId', 'integer');
		$this->addType('ausgangslage', 'string');
		$this->addType('ziele', 'string');
		$this->addType('inhalt', 'string');
		$this->addType('mehrwert', 'string');
		$this->addType('updatedAt', 'datetime');
	}
}
