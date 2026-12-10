<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NachweisCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * External partner directory row (FM-06; portal auth lands in FM-09).
 * Reminder mail goes ONLY to state=active partners — an `invited` row has
 * never proven mailbox ownership (FM-08, NN-09 spirit).
 *
 * @method int getProjectId()
 * @method void setProjectId(int $v)
 * @method string getEmail()
 * @method void setEmail(string $v)
 * @method string|null getDisplayName()
 * @method void setDisplayName(string|null $v)
 * @method string|null getOrgName()
 * @method void setOrgName(string|null $v)
 * @method string getState()
 * @method void setState(string $v)
 * @method string getLocale()
 * @method void setLocale(string $v)
 * @method bool getMailRemind()
 * @method void setMailRemind(bool $v)
 * @method \DateTime|null getCreatedAt()
 * @method void setCreatedAt(\DateTime|null $v)
 * @method \DateTime|null getLastLoginAt()
 * @method void setLastLoginAt(\DateTime|null $v)
 */
class Partner extends Entity
{
	public const STATE_INVITED = 'invited';
	public const STATE_ACTIVE = 'active';
	public const STATE_REVOKED = 'revoked';

	protected int $projectId = 0;
	protected string $email = '';
	protected ?string $displayName = null;
	protected ?string $orgName = null;
	protected string $state = self::STATE_INVITED;
	protected string $locale = 'de';
	protected bool $mailRemind = true;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $lastLoginAt = null;

	public function __construct()
	{
		$this->addType('projectId', 'integer');
		$this->addType('email', 'string');
		$this->addType('displayName', 'string');
		$this->addType('orgName', 'string');
		$this->addType('state', 'string');
		$this->addType('locale', 'string');
		$this->addType('mailRemind', 'boolean');
		$this->addType('createdAt', 'datetime');
		$this->addType('lastLoginAt', 'datetime');
	}
}
