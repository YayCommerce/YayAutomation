import { describe, expect, it } from 'vitest';

import { steps } from '@/routes/workflows/steps';

const slack = steps.send_slack_message!;
const discord = steps.send_discord_message!;
const googleChat = steps.send_google_chat_message!;
const telegram = steps.send_telegram_message!;
const url = 'https://hooks.slack.com/services/T0/B0/abc';
const byUrl = { post_with: 'url' };

describe('chat messages', () => {
  it('keep their own fields: Slack also says what it posts with', () => {
    expect(slack.normalize({ url, message: 'Hi', method: 'GET' })).toEqual({
      post_with: 'account',
      account: null,
      url,
      send_to: 'channel',
      channel: null,
      person: null,
      message: 'Hi',
      thread: false,
    });
    expect(discord.normalize({ url, message: 'Hi', post_with: 'url', send_to: 'person' })).toEqual({
      post_with: 'url',
      account: null,
      url,
      channel: null,
      message: 'Hi',
    });
  });

  it('check the URL and message as PHP validate() does', () => {
    for (const step of [slack, discord, googleChat]) {
      expect(step.firstIssue(step.normalize({ ...byUrl, url, message: 'Hi' }))).toBeNull();
      expect(step.firstIssue(step.normalize({ ...byUrl, url: '', message: 'Hi' }))?.field).toBe('url');
      expect(step.firstIssue(step.normalize({ ...byUrl, url: 'hooks.slack.com/x', message: 'Hi' }))?.field).toBe('url');
      expect(step.firstIssue(step.normalize({ ...byUrl, url: `${url}{{ order.number }}`, message: 'Hi' }))?.field).toBe(
        'url',
      );
      expect(step.firstIssue(step.normalize({ ...byUrl, url, message: '' }))?.field).toBe('message');
    }
  });

  it('Slack with an account needs the account and a channel or person, never a URL', () => {
    expect(slack.firstIssue(slack.normalize({ message: 'Hi' }))?.field).toBe('account');
    expect(slack.firstIssue(slack.normalize({ account: 7, message: 'Hi' }))?.field).toBe('channel');
    expect(slack.firstIssue(slack.normalize({ account: 7, send_to: 'person', message: 'Hi' }))?.field).toBe('person');
    const channel = { value: 'C1', label: '#orders' };
    expect(slack.firstIssue(slack.normalize({ account: 7, channel, message: 'Hi' }))).toBeNull();
    expect(slack.firstIssue(slack.normalize({ ...byUrl, channel: null, url, message: 'Hi' }))).toBeNull();
  });

  it('Discord with an account needs the account and a channel, never a URL', () => {
    expect(discord.firstIssue(discord.normalize({ message: 'Hi' }))?.field).toBe('account');
    expect(discord.firstIssue(discord.normalize({ account: 7, message: 'Hi' }))?.field).toBe('channel');
    const channel = { value: '101', label: '#orders' };
    expect(discord.firstIssue(discord.normalize({ account: 7, channel, message: 'Hi' }))).toBeNull();
    expect(discord.firstIssue(discord.normalize({ ...byUrl, url, message: 'Hi' }))).toBeNull();
  });

  it('Telegram needs an account and a chat, never a URL', () => {
    expect(telegram.normalize({ url, message: 'Hi' })).toEqual({ account: null, chat: null, message: 'Hi' });
    expect(telegram.firstIssue(telegram.normalize({ message: 'Hi' }))?.field).toBe('account');
    expect(telegram.firstIssue(telegram.normalize({ account: 7, message: 'Hi' }))?.field).toBe('chat');
    const chat = { value: '-1002231', label: 'Acme store team' };
    expect(telegram.firstIssue(telegram.normalize({ account: 7, chat, message: 'Hi' }))).toBeNull();
  });

  it('give later steps nothing', () => {
    expect([slack, discord, googleChat, telegram].map((step) => step.outputs({ url, message: 'Hi' }))).toEqual([
      [],
      [],
      [],
      [],
    ]);
  });
});
