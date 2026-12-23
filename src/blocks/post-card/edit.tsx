import {
  BlockControls,
  InspectorControls,
  store as blockEditorStore,
  useBlockProps,
  useInnerBlocksProps,
} from '@wordpress/block-editor';
import { createBlocksFromInnerBlocksTemplate } from '@wordpress/blocks';
import {
  Button,
  Notice,
  PanelBody,
  SearchControl,
  SelectControl,
  Spinner,
  ToolbarGroup,
} from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __ } from '@wordpress/i18n';
import { layout as LayoutIcon } from '@wordpress/icons';
import type { ComponentType } from 'react';

import {
  DEFAULT_EXCERPT_MAX_WORDS,
  fetchPosts,
  type PostItem,
} from '../shared/posts';
import { fetchPostTypes, type PostTypeItem } from '../shared/post-types';
import { useAnnouncement } from '../shared/use-announcement';
import { POST_CARD_ALLOWED_BLOCKS, POST_CARD_TEMPLATE } from './config';
import { detectActiveLayout, POST_CARD_VARIATIONS } from './variations';
import type { NormalizedSpacing } from '../shared/spacing';
import type { EmailBlockEditProps } from '../types';

interface PostCardAttributes {
  postType: string;
  postId: number;
  padding?: NormalizedSpacing;
  backgroundColor?: string;
}

export default function Edit({
  attributes,
  setAttributes,
  clientId,
}: EmailBlockEditProps<PostCardAttributes>): JSX.Element {
  const { postType = 'post', postId = 0 } = attributes;
  const [postTypes, setPostTypes] = useState<PostTypeItem[]>([]);
  const [posts, setPosts] = useState<PostItem[]>([]);
  const [loading, setLoading] = useState(false);
  const [page, setPage] = useState(1);
  const [search, setSearch] = useState('');
  const [hasMore, setHasMore] = useState(false);
  const [loadError, setLoadError] = useState(false);
  const [refresh, setRefresh] = useState(0);
  const { region: announcementRegion, announce } = useAnnouncement();
  const isSelected = useSelect(
    select => select(blockEditorStore).getSelectedBlockClientId() === clientId,
    [clientId]
  );
  const { replaceInnerBlocks } = useDispatch(blockEditorStore);
  const innerBlocks = useSelect(
    select =>
      select(blockEditorStore).getBlocksByClientId(clientId)[0]?.innerBlocks ??
      [],
    [clientId]
  );

  useEffect(() => {
    if (!isSelected) {
      return;
    }

    let active = true;
    fetchPostTypes()
      .then(items => {
        if (active) setPostTypes(items);
      })
      .catch(() => {
        if (active) setPostTypes([]);
      });

    return () => {
      active = false;
    };
  }, [isSelected]);

  useEffect(() => {
    if (!isSelected) {
      return;
    }

    let active = true;
    setLoading(true);
    announce(__('Loading posts…', 'campaignbridge'));
    setLoadError(false);
    const timer = window.setTimeout(
      () => {
        fetchPosts(
          postType,
          DEFAULT_EXCERPT_MAX_WORDS,
          page,
          search.trim(),
          postId
        )
          .then(({ items, has_more }) => {
            if (active) {
              setPosts(items);
              setHasMore(has_more);
              announce(
                items.length > 0
                  ? __('Posts loaded.', 'campaignbridge')
                  : __('No posts found.', 'campaignbridge')
              );
            }
          })
          .catch(() => {
            if (active) {
              setPosts([]);
              setHasMore(false);
              setLoadError(true);
              announce(__('Failed to load posts.', 'campaignbridge'));
            }
          })
          .finally(() => {
            if (active) setLoading(false);
          });
      },
      search ? 500 : 0
    );

    return () => {
      active = false;
      window.clearTimeout(timer);
    };
  }, [isSelected, postType, postId, page, search, refresh, announce]);

  const postTypeOptions = postTypes.map(item => ({
    label: item.label ?? String(item.id),
    value: String(item.id),
  }));
  const postOptions = posts.map(item => ({
    label: decodeEntities(
      typeof item.title === 'string'
        ? item.title
        : item.title?.rendered || item.label || String(item.id)
    ),
    value: String(item.id),
  }));
  const {
    padding = { top: 20, right: 0, bottom: 20, left: 0 },
    backgroundColor,
  } = attributes;
  const innerBlocksProps = useInnerBlocksProps(
    useBlockProps({
      className: 'cb-post-card',
      style: {
        padding: `${padding.top}px ${padding.right}px ${padding.bottom}px ${padding.left}px`,
        backgroundColor,
      },
    }),
    {
      allowedBlocks: POST_CARD_ALLOWED_BLOCKS,
      // Core seeds this only while the card is empty, inside its own layout
      // effect, and marks the change non-persistent. A card inserted from a
      // variation, or recomposed by the Layout control, already has children,
      // so the template is a no-op for it.
      template: POST_CARD_TEMPLATE,
      templateLock: false,
    }
  );

  const activeLayout = detectActiveLayout(innerBlocks);

  const applyLayout = (
    variation: (typeof POST_CARD_VARIATIONS)[number]
  ): void => {
    const variationBlocks = createBlocksFromInnerBlocksTemplate(
      variation.innerBlocks as Array<
        [string, Record<string, unknown>, unknown[]]
      >
    );
    if (variationBlocks.length > 0) {
      // Keep the Post Card selected so the Layout control stays available for
      // trying another layout.
      replaceInnerBlocks(clientId, variationBlocks);
    }
  };

  const layoutControls = POST_CARD_VARIATIONS.map(variation => ({
    icon: variation.icon as ComponentType,
    title: variation.title,
    isActive: activeLayout === variation.name,
    onClick: () => applyLayout(variation),
  }));

  return (
    <>
      <BlockControls>
        <ToolbarGroup
          isCollapsed
          title={__('Layout', 'campaignbridge')}
          icon={LayoutIcon}
          controls={layoutControls}
        />
      </BlockControls>
      <InspectorControls>
        <PanelBody title={__('Post', 'campaignbridge')} initialOpen>
          <SelectControl
            label={__('Post type', 'campaignbridge')}
            value={postType}
            options={postTypeOptions}
            onChange={value => {
              setPage(1);
              setSearch('');
              setAttributes({ postType: value, postId: 0 });
            }}
            __next40pxDefaultSize
            __nextHasNoMarginBottom
          />
          <SearchControl
            label={__('Search posts', 'campaignbridge')}
            value={search}
            onChange={value => {
              setPage(1);
              setSearch(value.slice(0, 200));
            }}
          />
          <SelectControl
            label={__('Post', 'campaignbridge')}
            value={String(postId)}
            options={[
              { label: __('Select a post', 'campaignbridge'), value: '0' },
              ...postOptions,
              ...(postId &&
              !postOptions.some(option => option.value === String(postId))
                ? [
                    {
                      label: __('Selected post unavailable', 'campaignbridge'),
                      value: String(postId),
                    },
                  ]
                : []),
            ]}
            onChange={value => setAttributes({ postId: Number(value) || 0 })}
            disabled={loading}
            __next40pxDefaultSize
            __nextHasNoMarginBottom
          />
          {loading && <Spinner />}
          {loadError && (
            <Notice status='error' isDismissible={false}>
              {__('Failed to load posts.', 'campaignbridge')}
              <Button
                variant='link'
                onClick={() => setRefresh(value => value + 1)}
              >
                {__('Retry', 'campaignbridge')}
              </Button>
            </Notice>
          )}
          {(page > 1 || hasMore) && (
            <div>
              <Button
                variant='secondary'
                disabled={loading || page === 1}
                onClick={() => setPage(value => value - 1)}
              >
                {__('Previous posts', 'campaignbridge')}
              </Button>
              <Button
                variant='secondary'
                disabled={loading || !hasMore}
                onClick={() => setPage(value => value + 1)}
              >
                {__('Next posts', 'campaignbridge')}
              </Button>
            </div>
          )}
        </PanelBody>
      </InspectorControls>
      <div {...innerBlocksProps} />
      {announcementRegion}
    </>
  );
}
