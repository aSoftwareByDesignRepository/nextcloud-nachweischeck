<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NachweisCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Typed project document (FM-04): a LINK to a Files node (file_id), never
 * a copy (NN-04). Internal uploads carry source=internal and no review
 * flag; partner submissions (Slice 3) carry source=partner and MUST carry
 * needs_review=1 (NN-01) — the only writer that may set source=partner is
 * the portal upload path, which always sets the review flag.
 *
 * @method int getProjectId()
 * @method void setProjectId(int $v)
 * @method string getKind()
 * @method void setKind(string $v)
 * @method int|null getFileId()
 * @method void setFileId(int|null $v)
 * @method string|null getLabel()
 * @method void setLabel(string|null $v)
 * @method string getSource()
 * @method void setSource(string $v)
 * @method bool getNeedsReview()
 * @method void setNeedsReview(bool $v)
 * @method string getUploadedBy()
 * @method void setUploadedBy(string $v)
 * @method \DateTime|null getCreatedAt()
 * @method void setCreatedAt(\DateTime|null $v)
 */
class ProjectDocument extends Entity
{
	protected int $projectId = 0;
	protected string $kind = '';
	protected ?int $fileId = null;
	protected ?string $label = null;
	protected string $source = 'internal';
	protected bool $needsReview = false;
	protected string $uploadedBy = '';
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('projectId', 'integer');
		$this->addType('kind', 'string');
		$this->addType('fileId', 'integer');
		$this->addType('label', 'string');
		$this->addType('source', 'string');
		$this->addType('needsReview', 'boolean');
		$this->addType('uploadedBy', 'string');
		$this->addType('createdAt', 'datetime');
	}
}
