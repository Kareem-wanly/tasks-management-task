import { useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import { TriangleAlertIcon, XIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';

interface SyncAlertBannerProps {
  /** Open sync problems (useSyncAlerts). */
  count: number;
}

/** App-wide notice for administrators; hidden on the sync page, and after "hide" until a new problem appears. */
export default function SyncAlertBanner({ count }: SyncAlertBannerProps) {
  const { pathname } = useLocation();
  const [hiddenAt, setHiddenAt] = useState(0);

  // Problems were solved since it was hidden: a new one shows it again.
  if (count < hiddenAt) setHiddenAt(count);

  if (count === 0 || count <= hiddenAt || pathname.startsWith('/sync')) return null;

  return (
    <div className="mx-auto w-full max-w-7xl px-4 pt-4 md:px-8">
      <div role="alert" className="flex items-center gap-3 rounded-xl border border-destructive/30 bg-destructive/10 px-4 py-2.5 text-sm">
        <TriangleAlertIcon className="size-4 shrink-0 text-destructive" />
        <span className="flex-1">
          {count === 1 ? '1 Bitrix24 sync problem needs' : `${count} Bitrix24 sync problems need`} your attention.
        </span>
        <Button asChild size="sm" variant="outline">
          <Link to="/sync">Open sync page</Link>
        </Button>
        <Button type="button" size="icon-sm" variant="ghost" aria-label="Hide until a new problem" onClick={() => setHiddenAt(count)}>
          <XIcon />
        </Button>
      </div>
    </div>
  );
}
