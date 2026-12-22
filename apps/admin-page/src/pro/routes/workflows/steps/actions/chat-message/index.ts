import type { ComponentType } from 'react';
import { __ } from '@wordpress/i18n';

import { defineStep } from '@/routes/workflows/steps/core/defineStep';
import type { Config, StepFormProps } from '@/routes/workflows/steps/core/types';
import { httpDetail, HttpRunDetail } from '../send-http-request/RunDetail';
import { chatFooter } from './Footer';
import { schema, type ChatStepId } from './schema';
import { SlackForm } from './SlackForm';

/**
 * One chat app's step: fields drawn from the catalog, Send test, and run history as Send HTTP
 * request's. With `where`, a preview of the message titled with where it goes.
 */
const chatStep = (
  id: ChatStepId,
  app: string,
  { Form, where }: { Form?: ComponentType<StepFormProps<Config>>; where?: (config: Config) => string } = {},
) =>
  defineStep({
    id,
    kind: 'action',
    schema: schema(id),
    Form,
    Footer: chatFooter(app, where),
    result: (step, _run, summary) => httpDetail(step)?.line ?? summary,
    Detail: HttpRunDetail,
  });

const pickedLabel = (value: unknown) => (value as { label?: string } | null)?.label ?? '';

/** The channel picked, or a direct message; a webhook URL doesn't say. */
const slackWhere = (config: Config) => {
  if (config.post_with !== 'account') return '';
  return config.send_to === 'person'
    ? __('Direct message', 'yaymatik-automation-for-woocommerce')
    : pickedLabel(config.channel);
};

export const sendSlackMessageStep = () =>
  chatStep('send_slack_message', 'Slack', { Form: SlackForm, where: slackWhere });
export const sendDiscordMessageStep = () => chatStep('send_discord_message', 'Discord');
export const sendGoogleChatMessageStep = () => chatStep('send_google_chat_message', 'Google Chat');
