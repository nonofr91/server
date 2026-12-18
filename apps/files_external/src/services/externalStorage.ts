/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { AxiosResponse } from '@nextcloud/axios'
import type { ContentsWithRoot } from '@nextcloud/files'
import type { OCSResponse } from '@nextcloud/typings/ocs'
import type { IStorage } from '../types.ts'

import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { Folder, Permission } from '@nextcloud/files'
import { generateOcsUrl, generateRemoteUrl, generateUrl } from '@nextcloud/router'
import { StorageStatus } from '../types.ts'

export const rootPath = `/files/${getCurrentUser()?.uid}`

/**
 * https://github.com/nextcloud/server/blob/ac2bc2384efe3c15ff987b87a7432bc60d545c67/apps/files_external/lib/Controller/ApiController.php#L71-L97
 */
export type MountEntry = {
	name: string
	path: string
	type: 'dir'
	backend: 'SFTP'
	scope: 'system' | 'personal'
	permissions: number
	id: number
	class: string
	config: IStorage
}

/**
 * Convert an OCS api result (mount entry) to a Folder instance
 *
 * @param ocsEntry - The OCS mount entry
 */
function entryToFolder(ocsEntry: MountEntry): Folder {
	const path = (ocsEntry.path + '/' + ocsEntry.name).replace(/^\//gm, '')
	return new Folder({
		// a mount id is not a fileid — a string id keeps getNodesById from
		// matching the dav node that shares the mount point
		id: `extstorage-mount-${ocsEntry.id}`,
		// mount entries are not dav resources: they need a store key that does
		// not collide with the dav node of the mount point. The pathname still
		// ends with root + path so node.path stays usable for navigation, and
		// isDavResource=false keeps dav-only actions (download) off the row.
		source: generateRemoteUrl('files_external' + rootPath + '/' + path),
		root: rootPath,
		owner: getCurrentUser()?.uid || null,
		permissions: ocsEntry.config.status !== StorageStatus.Success
			? Permission.NONE
			: ocsEntry?.permissions || Permission.READ,
		attributes: {
			displayName: path,
			// id is a node data field, not an attribute — keep the mount id
			// reachable under a name that survives the node factory
			mountId: ocsEntry.id,
			...ocsEntry,
		},
	})
}

/**
 * Fetch the contents of external storage mounts
 */
export async function getContents(): Promise<ContentsWithRoot> {
	const response = await axios.get(generateOcsUrl('apps/files_external/api/v1/mounts')) as AxiosResponse<OCSResponse<MountEntry[]>>
	const contents = response.data.ocs.data.map(entryToFolder)

	return {
		folder: new Folder({
			id: 0,
			source: generateRemoteUrl('dav' + rootPath),
			root: rootPath,
			owner: getCurrentUser()?.uid || null,
			permissions: Permission.READ,
		}),
		contents,
	}
}

/**
 * Get the status of an external storage mount
 *
 * @param id - The storage ID
 * @param global - Whether the storage is global or user specific
 */
export function getStatus(id: number, global = true) {
	const type = global ? 'userglobalstorages' : 'userstorages'
	return axios.get(generateUrl(`apps/files_external/${type}/${id}?testOnly=false`)) as Promise<AxiosResponse<IStorage>>
}
