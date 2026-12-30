import { ConfigField } from '../../core/fields/ConfigField';
import { SearchSelect } from '../../core/fields/SearchSelect';
import type { DrawnField } from '../../core/fields/StepForm';

/** The step's one coupon, by its code, from the published coupons the server searches. */
export function CouponField({ id, field, value, onChange, invalid, errors }: DrawnField & { id: string }) {
  const code = typeof value === 'string' ? value : '';
  return (
    <ConfigField label={field.label} htmlFor={id} description={field.help} errors={errors}>
      <SearchSelect
        id={id}
        type="coupon"
        single
        value={code ? [code] : []}
        onChange={(codes) => onChange(codes[0] ?? '')}
        invalid={invalid}
      />
    </ConfigField>
  );
}
