<template>
  <a-trigger trigger="click" position="br" :popup-style="{ padding: 0 }" unmount-on-close>
    <template #default>
      <a-badge :count="unreadMsg.length" :offset="[4, 4]">
        <a-button type="text" shape="square" :aria-label="t('layout.notice.title')">
          <template #icon><icon-email /></template>
        </a-button>
      </a-badge>
    </template>
    <template #content>
      <div class="header-msg">
        <div class="header-msg-top">
          <p>{{ t('layout.notice.title') }}</p>
          <a-button v-if="unreadMsg.length > 0" class="clear-btn" type="text" size="small" @click="setRead('all')">{{
            t('layout.notice.clear')
          }}</a-button>
        </div>
        <div v-if="unreadMsg.length > 0" class="msg-list narrow-scrollbar">
          <div v-for="(item, index) in unreadMsg" :key="index" class="msg-item">
            <div class="msg-body">
              <p class="msg-content">{{ item.content }}</p>
              <p class="msg-type">{{ item.type }}</p>
            </div>
            <p class="msg-time">{{ item.date }}</p>
            <div class="msg-actions">
              <a-button size="small" type="outline" @click="setRead('radio', item)">
                {{ t('layout.notice.setRead') }}
              </a-button>
            </div>
          </div>
        </div>

        <div v-else class="empty-list">
          <img :src="emptyImage" :alt="$t('layout.notice.emptyImageAlt')" loading="lazy" decoding="async" />
          <p>{{ t('layout.notice.empty') }}</p>
        </div>
        <div v-if="unreadMsg.length > 0" class="header-msg-bottom">
          <a-button class="header-msg-bottom-link" type="text" long @click="goDetail">{{
            t('layout.notice.viewAll')
          }}</a-button>
        </div>
      </div>
    </template>
  </a-trigger>
</template>
<script setup lang="ts">
import { IconEmail } from '@arco-design/web-vue/es/icon';
import { storeToRefs } from 'pinia';
import { useRouter } from 'vue-router';

import emptyImage from '@/assets/assets-empty.svg';
import { t } from '@/locales';
import { useNotificationStore } from '@/store';
import type { NotificationItem } from '@/types/interface';

const router = useRouter();
const store = useNotificationStore();
const { msgData, unreadMsg } = storeToRefs(store);

const setRead = (type: string, item?: NotificationItem) => {
  const changeMsg = msgData.value;
  if (type === 'all') {
    changeMsg.forEach((e) => {
      e.status = false;
    });
  } else {
    changeMsg.forEach((e) => {
      if (e.id === item?.id) {
        e.status = false;
      }
    });
  }
  store.setMsgData(changeMsg);
};

const goDetail = () => {
  router.push('/detail/secondary');
};
</script>
<style lang="less" scoped>
.header-msg {
  width: 400px;
  max-width: calc(100vw - 24px);
  padding: 0;
  color: var(--color-text-1);
  background: var(--color-bg-2);

  .empty-list {
    text-align: center;
    padding: 48px 0;
    font-size: 14px;
    line-height: 22px;
    color: var(--color-text-3);

    img {
      width: 48px;
    }

    p {
      margin-top: 8px;
    }
  }

  &-top {
    position: relative;
    font-size: 16px;
    font-weight: 500;
    line-height: 24px;
    color: var(--color-text-1);
    text-align: left;
    padding: 12px 16px 4px;
    display: flex;
    align-items: center;
    justify-content: space-between;

    .clear-btn {
      right: 4px;
    }
  }

  &-bottom {
    align-items: center;
    display: flex;
    justify-content: center;
    padding: 8px;
    border-top: 1px solid var(--color-border-2);

    &-link {
      text-decoration: none;
      cursor: pointer;
      color: var(--color-text-3);
    }
  }

  .msg-list {
    max-height: 360px;
    overflow-y: auto;
    padding: 8px;
  }

  .msg-item {
    position: relative;
    overflow: hidden;
    width: 100%;
    padding: 12px 16px;
    padding-right: 120px;
    border-radius: 4px;
    font-size: 14px;
    line-height: 22px;
    color: var(--color-text-1);
    cursor: pointer;
    transition: background-color 0.2s linear;

    &:hover,
    &:focus-within {
      background-color: var(--color-fill-2);

      .msg-content {
        color: rgb(var(--primary-6));
      }

      .msg-actions {
        opacity: 1;
      }

      .msg-time {
        opacity: 0;
      }
    }

    .msg-content {
      margin-bottom: 8px;
      overflow-wrap: anywhere;
      transition: color 0.2s linear;
    }

    .msg-type {
      color: var(--color-text-3);
    }

    .msg-actions {
      opacity: 0;
      position: absolute;
      right: 16px;
      bottom: 16px;
      transition: opacity 0.2s ease;
    }

    .msg-time {
      position: absolute;
      right: 16px;
      bottom: 18px;
      color: var(--color-text-3);
      transition: opacity 0.2s ease;
      opacity: 1;
    }
  }
}
</style>
