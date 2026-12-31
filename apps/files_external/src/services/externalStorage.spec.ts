/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { MountEntry } from './externalStorage.ts'

import { describe, expect, test, vi } from 'vitest'

const axios = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: axios }))
vi.mock('@nextcloud/auth', () => ({
	getCurrentUser: () => ({ uid: 'admin', isAdmin: true }),
}))

const { getContents } = await import('./externalStorage.ts')

function mountEntry(overrides: Partial<MountEntry> = {}): MountEntry {
	return {
		name: 'NAS',
		path: '',
		type: 'dir',
		backend: 'SFTP',
		scope: 'system',
		permissions: 31,
		id: 5,
		class: 'files_external_sftp',
		config: { status: 0 } as MountEntry['config'],
		...overrides,
	}
}

describe('entryToFolder via getContents', () => {
	test('mount nodes get an identity that cannot collide with the dav node', async () => {
		axios.get.mockResolvedValue({
			data: { ocs: { data: [mountEntry()] } },
		})

		const { contents } = await getContents()
		const mount = contents[0]!

		// a mount id is not a fileid — a numeric id would also match the real
		// dav node of the mount point in the files store
		expect(mount.id).toBe('extstorage-mount-5')
		// the store is keyed by source: the mount entry gets its own URL so it
		// never collides with the regular remote.php/dav node of the mount point
		expect(mount.source).toContain('/remote.php/files_external/files/admin/NAS')
		expect(mount.source).not.toContain('/remote.php/dav/')
		// path is derived from the source URL and must keep the mount point
		expect(mount.path).toBe('/NAS')
		expect(mount.basename).toBe('NAS')
		// not a dav resource: dav-only actions like download stay off the row
		expect(mount.isDavResource).toBe(false)
		// consumers that need the mount id read it from the attributes
		expect(mount.attributes.mountId).toBe(5)
		expect(mount.attributes.scope).toBe('system')
		expect(mount.attributes.backend).toBe('SFTP')
	})
})
