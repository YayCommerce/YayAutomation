import { ChevronLeft } from 'lucide-react';
import { useNavigate } from 'react-router';
import { __ } from '@wordpress/i18n';

import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { SegmentRuleList } from './SegmentRules';
import { useSegmentTemplatesQuery, type SegmentTemplate } from './segments.query';

/** Segment templates, in the Template Library's card style: text only. Use opens one in the editor. */
export default function SegmentTemplatesPage() {
  const { data: templates, error } = useSegmentTemplatesQuery();
  const navigate = useNavigate();

  return (
    <div className="mx-4 my-6 max-w-7xl grow 2xl:mx-auto">
      <div className="bg-card rounded-xl border">
        <div className="flex items-start gap-2 border-b px-5 py-4">
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={__('Back to segments', 'yaymatik-automation-for-woocommerce')}
            onClick={() => navigate('/segments')}
          >
            <ChevronLeft />
          </Button>
          <div>
            <h3 className="text-lg font-semibold">{__('Segment templates', 'yaymatik-automation-for-woocommerce')}</h3>
            <p className="text-muted-foreground text-[13px]">
              {__(
                'Pick a group. Use opens it in the editor, where you can change any value.',
                'yaymatik-automation-for-woocommerce',
              )}
            </p>
          </div>
        </div>
        <div className="grid grid-cols-[repeat(auto-fill,minmax(max(280px,calc((100%-3rem)/4)),1fr))] gap-4 px-5 py-4">
          {error ? (
            <p className="text-destructive text-sm">{error.message}</p>
          ) : templates ? (
            templates.map((template) => (
              <TemplateCard
                key={template.id}
                template={template}
                onUse={() => navigate(`/segments/new?template=${encodeURIComponent(template.id)}`)}
              />
            ))
          ) : (
            [0, 1, 2, 3].map((i) => <Skeleton key={i} className="h-44 rounded-xl" />)
          )}
        </div>
      </div>
    </div>
  );
}

function TemplateCard({ template, onUse }: { template: SegmentTemplate; onUse: () => void }) {
  return (
    <div className="bg-card text-card-foreground hover:border-primary flex flex-col overflow-hidden rounded-xl border transition-[border-color,box-shadow] hover:shadow-[0_6px_18px_-10px_color-mix(in_srgb,var(--primary)_60%,transparent)]">
      <div className="flex flex-1 flex-col gap-1 px-4 pt-3.5 pb-4">
        <span className="text-muted-foreground text-[11px]/4 font-semibold tracking-wide uppercase">
          {template.plugin || 'WooCommerce'}
        </span>
        <span className="font-semibold">{template.label}</span>
        {template.description && (
          <p className="text-muted-foreground line-clamp-2 text-[13px]">{template.description}</p>
        )}
        <SegmentRuleList criteria={template} />
        <div className="mt-auto flex justify-end pt-3">
          <Button size="sm" onClick={onUse}>
            {__('Use', 'yaymatik-automation-for-woocommerce')}
          </Button>
        </div>
      </div>
    </div>
  );
}
