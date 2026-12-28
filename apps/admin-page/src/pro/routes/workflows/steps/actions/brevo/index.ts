import { defineStep } from '@/routes/workflows/steps/core/defineStep';
import { ConsentNote } from '../mailchimp';
import { httpDetail, HttpRunDetail } from '../send-http-request/RunDetail';

export const addBrevoContactStep = () =>
  defineStep({
    id: 'add_brevo_contact',
    kind: 'action',
    Footer: ConsentNote,
    result: (step, _run, summary) => httpDetail(step)?.line ?? summary,
    Detail: HttpRunDetail,
  });
