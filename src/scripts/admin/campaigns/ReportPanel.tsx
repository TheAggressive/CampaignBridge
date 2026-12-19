import { Button, Notice } from '@wordpress/components';
import { Fragment, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { apiFailure, getCampaignReport } from './api';
import type { ApiFailure, CampaignReport } from './types';

interface Props {
  campaignId: string;
  providerName: string;
}

/** An explicit provider read with an honest retrieval time and unknown values. */
export function ReportPanel({ campaignId, providerName }: Props): JSX.Element {
  const [report, setReport] = useState<CampaignReport | null>(null);
  const [busy, setBusy] = useState(false);
  const [failure, setFailure] = useState<ApiFailure | null>(null);

  const load = () => {
    setBusy(true);
    setFailure(null);
    getCampaignReport(campaignId)
      .then(setReport)
      .catch(caught =>
        setFailure(
          apiFailure(
            caught,
            __('The campaign report could not be loaded.', 'campaignbridge')
          )
        )
      )
      .finally(() => setBusy(false));
  };

  const unavailable = __('Unavailable', 'campaignbridge');
  const time = (value: string | null) =>
    value ? (
      <time dateTime={value}>{new Date(value).toLocaleString()}</time>
    ) : (
      unavailable
    );

  const labels: Record<keyof CampaignReport['metrics'], string> = {
    emails_sent: __('Emails sent', 'campaignbridge'),
    hard_bounces: __('Hard bounces', 'campaignbridge'),
    soft_bounces: __('Soft bounces', 'campaignbridge'),
    opens: __('Total opens', 'campaignbridge'),
    unique_opens: __('Unique opens', 'campaignbridge'),
    clicks: __('Total clicks', 'campaignbridge'),
    unique_clickers: __('Unique recipients who clicked', 'campaignbridge'),
    unsubscribed: __('Unsubscribes', 'campaignbridge'),
    abuse_reports: __('Abuse reports', 'campaignbridge'),
  };

  return (
    <section className='cb-admin-card campaignbridge-campaigns__report'>
      <div className='campaignbridge-campaigns__section-header'>
        <h3>{__('Campaign report', 'campaignbridge')}</h3>
        <Button
          variant='secondary'
          isBusy={busy}
          disabled={busy}
          accessibleWhenDisabled
          onClick={load}
        >
          {report
            ? __('Refresh report', 'campaignbridge')
            : __('Load report', 'campaignbridge')}
        </Button>
      </div>
      <div aria-live='polite' aria-busy={busy}>
        {busy && <p>{__('Retrieving report…', 'campaignbridge')}</p>}
        {failure && (
          <Notice status='error' isDismissible={false}>
            {failure.message}
            {failure.retryAfter !== null && failure.retryAfter > 0 && (
              <p>
                {sprintf(
                  /* translators: %d: seconds the provider requested before retrying. */
                  _n(
                    'Retry after %d second.',
                    'Retry after %d seconds.',
                    failure.retryAfter,
                    'campaignbridge'
                  ),
                  failure.retryAfter
                )}
              </p>
            )}
            {report && (
              <p>
                {__('Showing the last retrieved report.', 'campaignbridge')}
              </p>
            )}
          </Notice>
        )}
        {report && (
          <>
            <dl>
              <dt>{__('Source', 'campaignbridge')}</dt>
              <dd>{providerName}</dd>
              <dt>{__('Retrieved', 'campaignbridge')}</dt>
              <dd>{time(report.fetched_at)}</dd>
              <dt>{__('Sent at', 'campaignbridge')}</dt>
              <dd>{time(report.sent_at)}</dd>
              <dt>{__('Last reported open', 'campaignbridge')}</dt>
              <dd>{time(report.last_open_at)}</dd>
              <dt>{__('Last reported click', 'campaignbridge')}</dt>
              <dd>{time(report.last_click_at)}</dd>
              {Object.entries(labels).map(([key, label]) => {
                const count =
                  report.metrics[key as keyof CampaignReport['metrics']];
                return (
                  <Fragment key={key}>
                    <dt>{label}</dt>
                    <dd>
                      {count === null ? unavailable : count.toLocaleString()}
                    </dd>
                  </Fragment>
                );
              })}
            </dl>
            <p className='campaignbridge-campaigns__guidance'>
              {__(
                'Sent counts describe the provider’s send activity. Inbox delivery is unavailable, and open or click tracking may be incomplete.',
                'campaignbridge'
              )}
            </p>
          </>
        )}
      </div>
    </section>
  );
}
