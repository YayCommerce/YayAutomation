import { defineStep } from '@/routes/workflows/steps/core/defineStep';
import { schema } from '../chat-message/schema';
import { httpDetail, HttpRunDetail } from '../send-http-request/RunDetail';
import { SmsFooter } from './Footer';

export const sendTwilioSmsStep = () =>
  defineStep({
    id: 'send_twilio_sms',
    kind: 'action',
    schema: schema('send_twilio_sms'),
    Footer: SmsFooter,
    result: (step, _run, summary) => httpDetail(step)?.line ?? summary,
    Detail: HttpRunDetail,
  });
