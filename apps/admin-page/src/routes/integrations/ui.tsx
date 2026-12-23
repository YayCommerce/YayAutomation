import { CircleCheck, CircleX, Hash, KeyRound, Mail, MessageCircle, Send, type LucideIcon } from 'lucide-react';

import { cn } from '@/lib/utils';
import { appBadge } from '@/routes/workflows/shared/ui/WorkflowStatusBadge';

export const warnBadge = cn(appBadge, 'bg-warning-soft text-warning-soft-foreground');
export const okBadge = cn(appBadge, 'bg-success/15 text-success-soft-foreground');
export const mutedBadge = cn(appBadge, 'bg-muted text-muted-foreground-600');

/** PHP `AppType::icon()` names. */
const appIcons: Record<string, LucideIcon> = {
  'key-round': KeyRound,
  hash: Hash,
  'message-circle': MessageCircle,
  send: Send,
  mail: Mail,
};

/** An app's tile as `PluginIcon` draws another plugin's (neutral), with its lucide icon. */
export function AppTile({ icon }: { icon: string }) {
  const Icon = appIcons[icon] ?? KeyRound;
  return (
    <span className="bg-muted text-foreground flex size-7 shrink-0 items-center justify-center rounded-md">
      <Icon className="size-4" aria-hidden />
    </span>
  );
}

/** A plugin's wordpress.org icon, else its one-colour logo or its initial on a neutral tile. */
export function PluginLogo({ icon, logo, name }: { icon: string; logo: string; name: string }) {
  if (icon) return <img src={icon} alt="" className="size-7.5 shrink-0 rounded-lg" />;
  const mask = `url("${logo}") center / contain no-repeat`;
  return (
    <span className="bg-muted text-foreground flex size-7 shrink-0 items-center justify-center rounded-md text-sm font-semibold">
      {logo ? (
        <span aria-hidden className="size-4 bg-current" style={{ mask, WebkitMask: mask }} />
      ) : (
        <span aria-hidden>{name.replace(/^Yay/, '').charAt(0)}</span>
      )}
    </span>
  );
}

/** A check's result: ok or failed line. */
export function CheckResult({ ok, message }: { ok: boolean; message: string }) {
  return (
    <div className="flex items-center gap-2 rounded-lg border p-3 text-[13px]">
      {ok ? (
        <CircleCheck className="text-success size-4 shrink-0" aria-hidden />
      ) : (
        <CircleX className="text-destructive size-4 shrink-0" aria-hidden />
      )}
      <span className="font-medium">{message}</span>
    </div>
  );
}
