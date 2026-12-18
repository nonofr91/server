/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IView } from '@nextcloud/files'
import type { IStorage } from '../types.ts'

import { Folder, Permission } from '@nextcloud/files'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { getStatus } from '../services/externalStorage.ts'
import { StorageStatus } from '../types.ts'
import { action } from './inlineStorageCheckAction.ts'

vi.mock('@nextcloud/dialogs', { spy: true })
vi.mock('../services/externalStorage.ts', () => ({
	getStatus: vi.fn(),
}))

const externalStorageView = {
	id: 'extstoragemounts',
	name: 'External storage',
} as IView

function storage() {
	return new Folder({
		id: 1,
		source: 'https://cloud.domain.com/remote.php/dav/files/admin/Foo/',
		owner: 'admin',
		root: '/files/admin',
		permissions: Permission.ALL,
		attributes: {
			scope: 'system',
		},
	})
}

describe('Inline storage check action', () => {
	beforeEach(() => {
		vi.mocked(getStatus).mockReset()
	})

	test('renders nothing when the storage check succeeds', async () => {
		// renderInline's return value is only attached to the row after the
		// awaited check resolves — a successful check must render nothing at
		// all, otherwise the "Checking storage …" label stays stuck on the row
		vi.mocked(getStatus).mockResolvedValue({
			data: { status: StorageStatus.Success } as IStorage,
		} as Awaited<ReturnType<typeof getStatus>>)

		const result = await action.renderInline!({
			nodes: [storage()],
			view: externalStorageView,
			folder: {} as Folder,
			contents: [],
		})
		expect(result).toBeNull()
	})

	test('renders an error indicator when the storage check fails', async () => {
		vi.mocked(getStatus).mockResolvedValue({
			data: {
				status: StorageStatus.Error,
				statusMessage: 'Cannot reach the server',
				userProvided: false,
				authMechanism: 'password::password',
			} as IStorage,
		} as Awaited<ReturnType<typeof getStatus>>)

		const result = await action.renderInline!({
			nodes: [storage()],
			view: externalStorageView,
			folder: {} as Folder,
			contents: [],
		})
		expect(result).toBeInstanceOf(HTMLElement)
		expect(result!.className).toBe('files-list__row-status')
		expect(result!.querySelector('.files-list__row-status--error')).not.toBeNull()
	})

	test('renders a warning indicator when credentials are missing', async () => {
		vi.mocked(getStatus).mockResolvedValue({
			data: {
				status: StorageStatus.Error,
				userProvided: true,
				authMechanism: 'password::global::user',
			} as IStorage,
		} as Awaited<ReturnType<typeof getStatus>>)

		const result = await action.renderInline!({
			nodes: [storage()],
			view: externalStorageView,
			folder: {} as Folder,
			contents: [],
		})
		expect(result).toBeInstanceOf(HTMLElement)
		expect(result!.querySelector('.files-list__row-status--warning')).not.toBeNull()
	})

	test('renders nothing for multiple nodes', async () => {
		const result = await action.renderInline!({
			nodes: [storage(), storage()],
			view: externalStorageView,
			folder: {} as Folder,
			contents: [],
		})
		expect(result).toBeNull()
		expect(getStatus).not.toHaveBeenCalled()
	})
})
