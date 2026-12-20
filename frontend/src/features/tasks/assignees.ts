import type { UserOption } from '@/types/api';

/**
 * Who can be picked as assignee. A Bitrix24 task always has a responsible
 * person and only a Bitrix24 user can be it, so others are left out; the
 * current assignee stays listed so the field still shows them.
 */
export function assigneeChoices<T extends UserOption>(members: T[], bitrixOnly: boolean, currentId: number | null): T[] {
  return bitrixOnly ? members.filter((m) => m.is_bitrix_user === true || m.id === currentId) : members;
}
