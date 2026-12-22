import { describe, expect, it } from 'vitest';

import { steps } from '@/routes/workflows/steps';

const slack = steps.send_slack_message!;
const discord = steps.send_discord_message!;
const googleChat = steps.send_google_chat_message!;
const url = 'https://hooks.slack.com/services/T0/B0/abc';

describe('chat messages', () => {
  it('keep their own fields: Slack also says what it posts with', () => {
    expect(slack.normalize({ url, message: 'Hi', method: 'GET' })).toEqual({ post_with: 'url', url, message: 'Hi' });
    expect(discord.normalize({ url, message: 'Hi', post_with: 'url' })).toEqual({ url, message: 'Hi' });
  });

  it('check the URL and message as PHP validate() does', () => {
    for (const step of [slack, discord, googleChat]) {
      expect(step.firstIssue(step.normalize({ url, message: 'Hi' }))).toBeNull();
      expect(step.firstIssue(step.normalize({ url: '', message: 'Hi' }))?.field).toBe('url');
      expect(step.firstIssue(step.normalize({ url: 'hooks.slack.com/x', message: 'Hi' }))?.field).toBe('url');
      expect(step.firstIssue(step.normalize({ url: `${url}{{ order.number }}`, message: 'Hi' }))?.field).toBe('url');
      expect(step.firstIssue(step.normalize({ url, message: '' }))?.field).toBe('message');
    }
  });

  it('give later steps nothing', () => {
    expect([slack, discord, googleChat].map((step) => step.outputs({ url, message: 'Hi' }))).toEqual([[], [], []]);
  });
});
