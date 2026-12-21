import { Button, Notice } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { apiFailure } from './api';
import {
  dismissOnboarding,
  onboardingProgress,
  type OnboardingState,
} from './onboarding';

/**
 * First-run setup steps above the campaign list. Each step reflects stored
 * state, so a step reopens if its prerequisite is removed. The checklist can
 * be dismissed only once the required steps are done.
 */
export function OnboardingChecklist({
  initial,
  onCreateCampaign,
}: {
  initial: OnboardingState;
  onCreateCampaign: () => void;
}): JSX.Element | null {
  const [state, setState] = useState(initial);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [showSteps, setShowSteps] = useState(!initial.complete);

  if (!state.visible) return null;

  const dismiss = () => {
    setBusy(true);
    setError(null);
    dismissOnboarding()
      .then(setState)
      .catch(caught =>
        setError(
          apiFailure(
            caught,
            __('The checklist could not be dismissed.', 'campaignbridge')
          ).message
        )
      )
      .finally(() => setBusy(false));
  };

  const required = state.steps.filter(step => !step.optional);
  const done = required.filter(step => step.done).length;

  return (
    <section
      className='cb-admin-card campaignbridge-campaigns__onboarding'
      aria-labelledby='campaignbridge-onboarding-heading'
    >
      <div className='campaignbridge-campaigns__onboarding-head'>
        <span
          className='campaignbridge-campaigns__onboarding-icon'
          aria-hidden='true'
        >
          <span
            className={`dashicons ${state.complete ? 'dashicons-yes-alt' : 'dashicons-marker'}`}
          />
        </span>
        <div className='campaignbridge-campaigns__onboarding-title'>
          <h2 id='campaignbridge-onboarding-heading'>
            {state.complete
              ? __('You’re set up', 'campaignbridge')
              : __('Get set up', 'campaignbridge')}
          </h2>
          <span className='campaignbridge-campaigns__onboarding-progress'>
            {onboardingProgress(state.steps)}
          </span>
        </div>
        <progress
          className='campaignbridge-campaigns__onboarding-meter'
          value={done}
          max={required.length || 1}
          aria-label={__('Required setup steps completed', 'campaignbridge')}
        />
        {state.complete && (
          <div className='campaignbridge-campaigns__onboarding-actions'>
            <Button
              variant='link'
              aria-expanded={showSteps}
              aria-controls='campaignbridge-onboarding-steps'
              onClick={() => setShowSteps(value => !value)}
            >
              {showSteps
                ? __('Hide checklist', 'campaignbridge')
                : __('Review checklist', 'campaignbridge')}
            </Button>
            <Button variant='secondary' onClick={dismiss} isBusy={busy}>
              {__('Dismiss checklist', 'campaignbridge')}
            </Button>
          </div>
        )}
      </div>
      {state.dismissed && !state.complete && (
        <p>
          {__(
            'A setup step is no longer complete, so the checklist is back.',
            'campaignbridge'
          )}
        </p>
      )}
      <ol
        id='campaignbridge-onboarding-steps'
        className='campaignbridge-campaigns__onboarding-steps'
        hidden={state.complete && !showSteps}
      >
        {state.steps.map(step => (
          <li
            key={step.id}
            className={`campaignbridge-campaigns__onboarding-step${step.done ? ' is-done' : ''}`}
          >
            <span
              className='campaignbridge-campaigns__onboarding-mark'
              aria-hidden='true'
            >
              {step.done ? '✓' : ''}
            </span>
            <span className='campaignbridge-campaigns__onboarding-label'>
              <span id={`campaignbridge-onboarding-${step.id}`}>
                {step.label}
              </span>
              <span className='screen-reader-text'>
                {step.done
                  ? __('(done)', 'campaignbridge')
                  : __('(to do)', 'campaignbridge')}
              </span>
              {step.optional && (
                <span className='campaignbridge-campaigns__onboarding-optional'>
                  {__('Optional for HTML export', 'campaignbridge')}
                </span>
              )}
            </span>
            {!step.done && step.url && (
              <a
                href={step.url}
                aria-describedby={`campaignbridge-onboarding-${step.id}`}
              >
                {__('Set up', 'campaignbridge')}
              </a>
            )}
            {!step.done && step.id === 'campaign' && (
              <Button variant='link' onClick={onCreateCampaign}>
                {__('Create a campaign', 'campaignbridge')}
              </Button>
            )}
          </li>
        ))}
      </ol>
      {error && (
        <Notice status='error' isDismissible={false}>
          {error}
        </Notice>
      )}
    </section>
  );
}
