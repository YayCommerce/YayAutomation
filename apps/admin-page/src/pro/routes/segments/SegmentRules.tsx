import { SummaryText } from '@/routes/workflows/steps';
import { entityFields } from '@/routes/workflows/steps/actions/get-data/schema';
import { rulesSummary } from '@/routes/workflows/steps/conditions/criteria';
import type { CriteriaConfig } from '@/routes/workflows/steps/conditions/criteria/schema';

/** A segment's rules in words, as Get customers' card says them. */
export function SegmentRules({ criteria }: { criteria: CriteriaConfig }) {
  return <SummaryText text={rulesSummary(criteria, entityFields('customer'))} />;
}

/** Each rule on its own line, its values bold. */
export function SegmentRuleList({ criteria }: { criteria: CriteriaConfig }) {
  const fields = entityFields('customer');
  return (
    <ul className="text-muted-foreground [&_strong]:text-foreground mt-2 flex flex-col gap-0.5 text-[13px] [&_strong]:font-medium">
      {criteria.rules.map((rule, i) => (
        <li key={i}>
          <SummaryText text={rulesSummary({ match: criteria.match, rules: [rule] }, fields)} />
        </li>
      ))}
    </ul>
  );
}
