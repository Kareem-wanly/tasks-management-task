import { useQuery } from '@tanstack/react-query';
import bitrixSyncApi from '@/api/bitrixSyncApi';
import { queryKeys } from '@/api/queryKeys';
import { useAuth } from '@/lib/auth/AuthContext';
import type { BitrixSyncStatus } from '@/types/api';

/** Background check on every page; the sync page itself polls faster while it is open. */
const ALERT_POLL_MS = 60_000;

/** What needs an administrator: work that failed after all its tries, and imports that failed or died. */
export function syncProblemCount(status: BitrixSyncStatus): number {
  const brokenImports = status.entities.filter((entity) => entity.state === 'failed' || entity.state === 'stalled').length;

  return status.failures + brokenImports;
}

/** How many Bitrix24 sync problems are open; always 0 for people who can't manage the sync. */
export function useSyncAlerts(): number {
  const { can } = useAuth();
  const { data } = useQuery({
    queryKey: queryKeys.bitrixSync.status,
    queryFn: ({ signal }) => bitrixSyncApi.getStatus({ signal }),
    enabled: can('bitrix_sync.manage'),
    refetchInterval: ALERT_POLL_MS,
  });

  return data ? syncProblemCount(data) : 0;
}
