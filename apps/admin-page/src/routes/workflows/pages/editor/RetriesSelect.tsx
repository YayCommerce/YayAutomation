import { __, _n, sprintf } from '@wordpress/i18n';

import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { ConfigField } from '../../steps/core/fields/ConfigField';

const MAX_RETRIES = 5;

/** How many times a step tries again when it fails for a passing reason. */
export function RetriesSelect({
  value,
  note,
  onChange,
}: {
  value: number;
  /** What a retry of this step may do; '' for nothing. */
  note: string;
  onChange: (retries: number) => void;
}) {
  return (
    <ConfigField
      label={__('Retries', 'yaymatik-automation-for-woocommerce')}
      htmlFor="step-retries"
      description={[
        __(
          'If this step fails for a passing reason, try again after 1 minute, 5 minutes, 15 minutes, 1 hour, then 3 hours. The run waits meanwhile.',
          'yaymatik-automation-for-woocommerce',
        ),
        note,
      ]
        .filter(Boolean)
        .join(' ')}
      errors={[]}
    >
      <Select value={String(value)} onValueChange={(next) => onChange(Number(next))}>
        <SelectTrigger id="step-retries" className="w-full">
          <SelectValue />
        </SelectTrigger>
        <SelectContent>
          <SelectItem value="0">{__('No retries', 'yaymatik-automation-for-woocommerce')}</SelectItem>
          {Array.from({ length: MAX_RETRIES }, (_, index) => index + 1).map((times) => (
            <SelectItem key={times} value={String(times)}>
              {/* translators: %d: number of tries, e.g. 3 */}
              {sprintf(_n('%d time', '%d times', times, 'yaymatik-automation-for-woocommerce'), times)}
            </SelectItem>
          ))}
        </SelectContent>
      </Select>
    </ConfigField>
  );
}
