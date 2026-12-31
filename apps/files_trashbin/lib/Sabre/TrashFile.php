<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Trashbin\Sabre;

use OCA\Files_Trashbin\Trashbin;
use OCP\Files\ForbiddenException;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;

class TrashFile extends AbstractTrashFile {
	#[\Override]
	public function get() {
		try {
			// The item's internal path is the stored name minus its `.d<timestamp>`
			// suffix, so the stored path is rebuilt by appending it back. Going
			// through getTrashFilename() instead would re-truncate the full path —
			// prefix included — for names near the 250-byte filecache limit (#68185).
			$stream = $this->data->getStorage()->fopen($this->data->getInternalPath() . '.d' . $this->getDeletionTime(), 'rb');
		} catch (ForbiddenException) {
			throw new Forbidden();
		}
		if ($stream === false) {
			throw new NotFound();
		}
		return $stream;
	}

	#[\Override]
	public function getName(): string {
		return Trashbin::getTrashFilename($this->data->getName(), $this->getDeletionTime());
	}
}
