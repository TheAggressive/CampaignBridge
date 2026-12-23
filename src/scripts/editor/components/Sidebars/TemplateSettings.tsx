import { SelectControl, TextControl } from '@wordpress/components';
import { useEntityProp } from '@wordpress/core-data';
import { useCallback, useMemo } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

type TemplateMetaValue = boolean | string;
type TemplateMeta = Record<string, TemplateMetaValue | undefined>;

export interface TemplateSettingsProps {
  postType: string;
  postId: number;
}

interface TemplateMetaControls {
  getString: (key: string) => string;
  update: (key: string, value: TemplateMetaValue) => void;
}

function useTemplateMeta({
  postType,
  postId,
}: TemplateSettingsProps): TemplateMetaControls {
  const [rawValues = {}, setValues] = useEntityProp(
    'postType',
    postType,
    'meta',
    postId
  ) as [TemplateMeta, (values: TemplateMeta) => void, unknown];
  const values = useMemo(() => rawValues ?? {}, [rawValues]);
  const update = useCallback(
    (key: string, value: TemplateMetaValue) => {
      setValues({ ...values, [key]: value });
    },
    [setValues, values]
  );
  const getString = useCallback(
    (key: string): string =>
      typeof values[key] === 'string' ? values[key] : '',
    [values]
  );

  return { getString, update };
}

/** Basic template metadata for the native editor document sidebar. */
export function TemplateBasicSettings(
  props: TemplateSettingsProps
): JSX.Element {
  const { getString, update } = useTemplateMeta(props);
  const categoryOptions = [
    { label: __('General', 'campaignbridge'), value: 'general' },
    { label: __('Newsletter', 'campaignbridge'), value: 'newsletter' },
    { label: __('Promotional', 'campaignbridge'), value: 'promotional' },
    { label: __('Welcome', 'campaignbridge'), value: 'welcome' },
    { label: __('Custom', 'campaignbridge'), value: 'custom' },
  ];

  return (
    <>
      <SelectControl
        label={__('Category', 'campaignbridge')}
        value={getString('campaignbridge_template_category') || 'general'}
        options={categoryOptions}
        onChange={value => update('campaignbridge_template_category', value)}
        __nextHasNoMarginBottom
        __next40pxDefaultSize
      />
      <TextControl
        label={__('Subject Line', 'campaignbridge')}
        value={getString('campaignbridge_subject')}
        onChange={value => update('campaignbridge_subject', value)}
        placeholder={__('Enter email subject...', 'campaignbridge')}
        __nextHasNoMarginBottom
        __next40pxDefaultSize
      />
      <TextControl
        label={__('Preheader Text', 'campaignbridge')}
        value={getString('campaignbridge_preheader')}
        onChange={value => update('campaignbridge_preheader', value)}
        placeholder={__('Hidden preview text...', 'campaignbridge')}
        help={__('Shown in email client previews', 'campaignbridge')}
        __nextHasNoMarginBottom
        __next40pxDefaultSize
      />
    </>
  );
}

/** Sender and unsubscribe settings for the native editor. */
export function TemplateEmailSettings(
  props: TemplateSettingsProps
): JSX.Element {
  const { getString, update } = useTemplateMeta(props);

  return (
    <>
      <TextControl
        label={__('Sender Name', 'campaignbridge')}
        value={getString('campaignbridge_sender_name')}
        onChange={value => update('campaignbridge_sender_name', value)}
        placeholder={__('Your Name', 'campaignbridge')}
        __nextHasNoMarginBottom
        __next40pxDefaultSize
      />
      <TextControl
        label={__('Sender Email', 'campaignbridge')}
        value={getString('campaignbridge_sender_email')}
        onChange={value => update('campaignbridge_sender_email', value)}
        type='email'
        placeholder={__('sender@domain.com', 'campaignbridge')}
        help={__('Mailchimp uses this address for replies.', 'campaignbridge')}
        __nextHasNoMarginBottom
        __next40pxDefaultSize
      />
      <TextControl
        label={__('Unsubscribe URL', 'campaignbridge')}
        value={getString('campaignbridge_unsubscribe_url')}
        onChange={value => update('campaignbridge_unsubscribe_url', value)}
        type='url'
        placeholder={__('https://unsubscribe...', 'campaignbridge')}
        help={__(
          'Leave empty to use your email provider’s unsubscribe link. Mailchimp requires its own link, so leave this empty for Mailchimp campaigns.',
          'campaignbridge'
        )}
        __nextHasNoMarginBottom
        __next40pxDefaultSize
      />
    </>
  );
}

/** Compliance is authored directly in the email footer block. */
export function TemplateComplianceSettings(): JSX.Element {
  return (
    <p>
      {__(
        'Add an Email Compliance Footer block to the email to configure the sender identity, postal address and unsubscribe link.',
        'campaignbridge'
      )}
    </p>
  );
}
