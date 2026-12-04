import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive, toRefs } from 'vue';
import { render } from '@testing-library/vue';

const state = reactive({ data: null, busy: false, error: null, authUrl: null });
const calls = [];
const shareAnswer = {
  status: 'needs_share',
  project: 'g1',
  inviter: 'Alice',
  share_link: 'https://login.tailscale.com/admin/invite/s1',
};
// the answers the server gives to the next joins (the last one repeats)
let joinAnswers = [shareAnswer];
vi.mock('../../domain/collab/useCollab.js', () => ({
  useCollab: () => ({
    ...toRefs(state),
    refresh: async () => state.data,
    connect: async () => {
      calls.push(['connect']);
      return { authUrl: null, ...state.data };
    },
    signOut: async () => {
      calls.push(['signOut']);
      state.data.tailscale = { state: 'NeedsLogin', signed_in: false };
      return state.data;
    },
    enable: async () => state.data,
    invite: async (id, opts) => {
      calls.push(['invite', id, opts]);
      return 'openqda-invite:' + 'a'.repeat(40);
    },
    join: async (text, move) => {
      calls.push(['join', text, move]);
      return joinAnswers.length > 1 ? joinAnswers.shift() : joinAnswers[0];
    },
  }),
}));

import CollabWizard from './CollabWizard.vue';

const tick = () => new Promise((r) => setTimeout(r, 0));

describe('CollabWizard', () => {
  beforeEach(() => {
    calls.length = 0;
    joinAnswers = [shareAnswer];
    state.data = {
      tailscale: { state: 'Running', ip: '100.1.2.3' },
      projects: [{ id: 1, gid: 'g0', name: 'Interviews', role: 'primary' }],
      available: [],
      joins: [],
      oauth: true,
    };
    vi.stubGlobal('route', (n) => `/${n}`);
    vi.spyOn(window, 'open').mockImplementation(() => ({
      closed: false,
      location: {},
      focus() {},
      close() {},
    }));
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  const joins = () => calls.filter((c) => c[0] === 'join');

  /** Render the join dialog and submit an invitation. */
  const startJoin = async () => {
    const view = render(CollabWizard, { props: { show: true, mode: 'join' } });
    await vi.advanceTimersByTimeAsync(0);
    const input = view.baseElement.querySelector(
      '[data-test="wizard-invite-input"]'
    );
    input.value = 'openqda-invite:' + 'b'.repeat(40);
    input.dispatchEvent(new Event('input'));
    await vi.advanceTimersByTimeAsync(0);
    view.getByText('Join').click();
    await vi.advanceTimersByTimeAsync(0);
    return view;
  };

  it('invites: a pasted share link creates the invitation', async () => {
    const { getByText, baseElement } = render(CollabWizard, {
      props: { show: true, mode: 'invite', projectId: 1 },
    });
    await tick();
    getByText('Continue').click(); // project and role
    await tick();
    getByText('Open the sharing window').click();
    expect(window.open).toHaveBeenCalled();
    const input = baseElement.querySelector('[data-test="wizard-share-link"]');
    const paste = new Event('paste', { bubbles: true, cancelable: true });
    paste.clipboardData = {
      getData: () => 'https://login.tailscale.com/admin/invite/s1',
    };
    input.dispatchEvent(paste);
    await tick();
    await tick();
    expect(calls[0]).toEqual([
      'invite',
      1,
      {
        role: 'assistant',
        keyMode: 'share',
        shareLink: 'https://login.tailscale.com/admin/invite/s1',
      },
    ]);
    expect(getByText('Copy invitation')).toBeTruthy();
  });

  it('invites without a Tailscale account when one-time keys are configured', async () => {
    const { getByText } = render(CollabWizard, {
      props: { show: true, mode: 'invite', projectId: 1 },
    });
    await tick();
    getByText('Continue').click();
    await tick();
    getByText('Invite without a Tailscale account').click();
    await tick();
    await tick();
    expect(calls[0]).toEqual([
      'invite',
      1,
      {
        role: 'assistant',
        keyMode: 'auto',
        shareLink: null,
      },
    ]);
    expect(getByText('Copy invitation')).toBeTruthy();
  });

  it('joins: a tagged computer gets an explanation, not a sign-in loop', async () => {
    vi.useFakeTimers();
    state.data.tailscale = { state: 'Running', tags: ['tag:openqda'] };
    joinAnswers = [
      {
        status: 'needs_personal_account',
        project: 'g1',
        message: 'Only a person can accept a shared computer.',
      },
    ];
    const { getByText, queryByText } = await startJoin();
    await vi.advanceTimersByTimeAsync(8000);
    expect(joins()).toHaveLength(1);
    expect(
      getByText('Only a person can accept a shared computer.')
    ).toBeTruthy();
    expect(getByText('Sign out and sign in with my account')).toBeTruthy();
    expect(queryByText('Sign in')).toBeNull();
  });

  it('joins: a reconnecting computer waits, then joins by itself', async () => {
    vi.useFakeTimers();
    state.data.tailscale = {
      state: 'Starting',
      signed_in: true,
      started: true,
    };
    joinAnswers = [
      {
        status: 'needs_connection',
        reason: 'starting',
        project: 'g1',
        message: 'OpenQDA is reconnecting to Tailscale.',
      },
      shareAnswer,
    ];
    const { getByText, queryByText, baseElement } = await startJoin();
    expect(getByText(/reconnecting to Tailscale; this continues/)).toBeTruthy();
    expect(queryByText('Sign in')).toBeNull();
    await vi.advanceTimersByTimeAsync(4000);
    expect(joins()).toHaveLength(1);

    state.data.tailscale = { state: 'Running', signed_in: true, started: true };
    await vi.advanceTimersByTimeAsync(2000);
    expect(joins()).toHaveLength(2);
    expect(
      baseElement.querySelector('[data-test="wizard-accept"]')
    ).toBeTruthy();
  });

  it('joins: a disconnected computer is offered Reconnect', async () => {
    vi.useFakeTimers();
    state.data.tailscale = {
      state: 'Stopped',
      signed_in: true,
      started: false,
    };
    joinAnswers = [
      {
        status: 'needs_connection',
        reason: 'paused',
        project: 'g1',
        message: 'This computer is disconnected from Tailscale.',
      },
    ];
    const { getByText, queryByText } = await startJoin();
    expect(queryByText('Sign in')).toBeNull();
    getByText('Reconnect').click();
    await vi.advanceTimersByTimeAsync(0);
    expect(calls.some((c) => c[0] === 'connect')).toBe(true);
  });

  it('joins: a computer that never signed in is asked to sign in once', async () => {
    vi.useFakeTimers();
    state.data.tailscale = { state: 'NeedsLogin', signed_in: false };
    joinAnswers = [
      {
        status: 'needs_connection',
        reason: 'signin',
        project: 'g1',
        message: 'Sign in to Tailscale first.',
      },
    ];
    const { getByText } = await startJoin();
    expect(getByText('Sign in')).toBeTruthy();
    await vi.advanceTimersByTimeAsync(6000);
    expect(joins()).toHaveLength(1);
  });
});
