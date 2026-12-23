import { useState } from 'react';
import { Link } from 'react-router';
import { __, _n, sprintf } from '@wordpress/i18n';

import { cn } from '@/lib/utils';
import { Badge } from '@/components/ui/badge';
import { buttonVariants } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/routes/workflows/api/workflow.api';
import { SearchInput } from '@/routes/workflows/pages/list/library/SearchInput';
import { useAppsQuery } from './api/integrations.query';
import { appCards, type AppCard, type CardState, type Kind } from './cards';
import { AppTile, mutedBadge, okBadge, PluginLogo, warnBadge } from './ui';

const kinds = (): { value: Kind | null; label: string }[] => [
  { value: null, label: __('All apps', 'yaymatik-automation-for-woocommerce') },
  { value: 'plugin', label: __('WordPress plugins', 'yaymatik-automation-for-woocommerce') },
  { value: 'service', label: __('Online services', 'yaymatik-automation-for-woocommerce') },
  { value: 'api', label: __('Custom APIs', 'yaymatik-automation-for-woocommerce') },
];

const stateBadge: Record<CardState, string> = { on: okBadge, off: mutedBadge, warn: warnBadge };

/** One app as a card, in the Template Library's card style; the whole card opens it. */
function AppCardView({ card }: { card: AppCard }) {
  const cardClass =
    'bg-card text-card-foreground hover:border-primary flex flex-col gap-3 rounded-xl border p-4 transition-[border-color,box-shadow] hover:shadow-[0_6px_18px_-10px_color-mix(in_srgb,var(--primary)_60%,transparent)]';
  const action =
    card.action === 'install'
      ? __('Install', 'yaymatik-automation-for-woocommerce')
      : card.action === 'activate'
        ? __('Activate', 'yaymatik-automation-for-woocommerce')
        : card.action === 'manage'
          ? __('Manage', 'yaymatik-automation-for-woocommerce')
          : card.action === 'connect'
            ? __('Connect', 'yaymatik-automation-for-woocommerce')
            : null;
  const body = (
    <>
      <div className="flex items-start gap-3">
        {card.appIcon ? (
          <AppTile icon={card.appIcon} />
        ) : (
          <PluginLogo icon={card.icon ?? ''} logo={card.logo ?? ''} name={card.name} />
        )}
        <div className="min-w-0 flex-1">
          <div className="font-semibold">{card.name}</div>
          {card.about && <div className="text-muted-foreground mt-0.5 text-xs">{card.about}</div>}
          {!card.about && card.steps > 0 && (
            <div className="text-muted-foreground text-xs">
              {sprintf(
                /* translators: %d: number of steps */
                _n('%d step', '%d steps', card.steps, 'yaymatik-automation-for-woocommerce'),
                card.steps,
              )}
            </div>
          )}
        </div>
      </div>
      <div className="mt-auto flex items-center justify-between gap-2">
        <Badge variant="secondary" className={cn(stateBadge[card.state], 'max-w-44 truncate')}>
          {card.line}
        </Badge>
        {action && (
          <span
            className={buttonVariants({ size: 'sm', variant: card.action === 'manage' ? 'outline' : 'primary-soft' })}
          >
            {action}
          </span>
        )}
      </div>
    </>
  );
  if (card.action === 'install')
    return (
      <a
        href={`plugin-install.php?s=${encodeURIComponent(card.slug ?? '')}&tab=search&type=term`}
        className={cardClass}
      >
        {body}
      </a>
    );
  if (card.action === 'activate')
    return (
      <a href="plugins.php" className={cardClass}>
        {body}
      </a>
    );
  if (card.action)
    return (
      <Link to={`/integrations/apps/${card.id}${card.action === 'connect' ? '?add=1' : ''}`} className={cardClass}>
        {body}
      </Link>
    );
  return <div className={cardClass}>{body}</div>;
}

/** Kind filters beside the grid and a search, as the Template Library lays them out. */
export function AppsTab() {
  const [kind, setKind] = useState<Kind | null>(null);
  const [query, setQuery] = useState('');
  const { data, error, isPending } = useAppsQuery();
  const cards = data ? appCards(data) : [];
  const shown = cards.filter(
    (card) =>
      (!kind || card.kind === kind) &&
      `${card.name} ${card.about ?? ''}`.toLowerCase().includes(query.trim().toLowerCase()),
  );
  return (
    <div className="flex min-h-0 max-md:flex-col">
      <aside className="flex w-55 shrink-0 flex-col gap-0.5 border-r pr-3 max-md:w-full max-md:border-r-0 max-md:border-b max-md:pr-0 max-md:pb-3">
        {kinds().map(({ value, label }) => {
          const on = kind === value;
          const count = value ? cards.filter((card) => card.kind === value).length : cards.length;
          return (
            <button
              key={label}
              type="button"
              aria-pressed={on}
              onClick={() => setKind(value)}
              className={cn(
                'flex cursor-pointer items-center justify-between gap-2 rounded-md px-2 py-1.5 text-left text-[13.5px]',
                on ? 'bg-primary/12 text-primary font-semibold' : 'hover:bg-accent',
              )}
            >
              {label}
              <span className={cn('text-xs tabular-nums', on ? 'text-primary' : 'text-muted-foreground')}>{count}</span>
            </button>
          );
        })}
      </aside>
      <div className="flex min-w-0 flex-1 flex-col gap-4 pl-5 max-md:pt-4 max-md:pl-0">
        <SearchInput
          value={query}
          onChange={setQuery}
          placeholder={__('Find an app', 'yaymatik-automation-for-woocommerce')}
          className="max-w-xs"
        />
        {error ? (
          <p className="text-destructive text-[13px]">{errorMessage(error)}</p>
        ) : (
          <div className="grid grid-cols-[repeat(auto-fill,minmax(240px,1fr))] gap-3">
            {isPending
              ? Array.from({ length: 6 }, (_, i) => <Skeleton key={i} className="h-28 rounded-xl" />)
              : shown.map((card) => <AppCardView key={`${card.kind}:${card.id}`} card={card} />)}
          </div>
        )}
        {!isPending && !error && !shown.length && (
          <p className="text-muted-foreground text-[13px]">
            {__('No app found.', 'yaymatik-automation-for-woocommerce')}
          </p>
        )}
      </div>
    </div>
  );
}
