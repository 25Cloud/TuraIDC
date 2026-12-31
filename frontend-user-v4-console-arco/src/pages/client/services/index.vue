<template>
  <section class="client-services">
    <header class="client-page-heading">
      <h1>{{ $t('client.dashboard.quickMyServices') }}</h1>
      <a-button
        v-if="filters.quick_filter === 'expiring_7d'"
        type="text"
        :aria-label="t('client.dashboard.clearExpiry')"
        @click="clearExpiryFilter"
      >
        {{ t('client.dashboard.expiryWeek') }} ×
      </a-button>
    </header>
    <div class="service-toolbar">
      <a-button class="service-buy-button" type="primary" @click="openPublicProducts">
        {{ $t('client.services.goShopping') }}
      </a-button>
      <div class="service-filter-bar">
        <a-select
          v-model:popup-visible="selectPopups.status"
          class="service-status-filter"
          :model-value="filters.status"
          allow-clear
          role="combobox"
          :aria-label="$t('client.services.statusPlaceholder')"
          :aria-expanded="Boolean(selectPopups.status)"
          :placeholder="$t('client.services.statusPlaceholder')"
          @change="changeStatusFilter"
        >
          <a-option
            v-for="item in statusOptions"
            :key="item.value"
            :label="item.label"
            :value="item.value"
            role="option"
            :aria-selected="String(filters.status ?? '') === String(item.value ?? '')"
          />
        </a-select>
        <a-select
          v-model:popup-visible="selectPopups.catalog"
          class="service-filter-bar__catalog"
          :model-value="filters.catalog_type"
          allow-clear
          role="combobox"
          :aria-label="$t('client.services.catalogTypePlaceholder')"
          :aria-expanded="Boolean(selectPopups.catalog)"
          :placeholder="$t('client.services.catalogTypePlaceholder')"
          @change="pickCategory"
        >
          <a-option
            :label="$t('client.services.allProducts')"
            value=""
            role="option"
            :aria-selected="String(filters.catalog_type ?? '') === String('')"
          />
          <a-option
            v-for="item in catalogTypeOptions"
            :key="item.value"
            :label="`${item.label} (${item.count})`"
            :value="item.value"
            role="option"
            :aria-selected="String(filters.catalog_type ?? '') === String(item.value ?? '')"
          />
        </a-select>
        <a-select
          v-model:popup-visible="selectPopups.renewal"
          :model-value="filters.auto_renew"
          allow-clear
          role="combobox"
          :aria-label="$t('client.services.autoRenewPlaceholder')"
          :aria-expanded="Boolean(selectPopups.renewal)"
          :placeholder="$t('client.services.autoRenewPlaceholder')"
          @change="changeAutoRenewFilter"
        >
          <a-option
            :label="$t('client.services.allRenewals')"
            value=""
            role="option"
            :aria-selected="String(filters.auto_renew ?? '') === String('')"
          />
          <a-option
            :label="$t('client.services.autoRenew')"
            value="1"
            role="option"
            :aria-selected="String(filters.auto_renew ?? '') === String('1')"
          />
          <a-option
            :label="$t('client.services.autoRenewOff')"
            value="0"
            role="option"
            :aria-selected="String(filters.auto_renew ?? '') === String('0')"
          />
        </a-select>
        <a-input
          v-model="filters.keyword"
          :input-attrs="{ 'aria-label': $t('client.services.searchPlaceholder') }"
          allow-clear
          class="service-filter-bar__search"
          :placeholder="$t('client.services.searchPlaceholder')"
          @press-enter="handleSearch"
          @clear="handleSearch"
        >
          <template #prefix>
            <button
              class="service-filter-bar__submit"
              type="button"
              :aria-label="$t('client.services.searchInstances')"
              @click="handleSearch"
            >
              <service-icon name="filter-search" />
            </button>
          </template>
        </a-input>
      </div>
      <div class="service-toolbar-actions">
        <a-tooltip v-if="!listError" :content="$t('serviceConsole.refresh')">
          <a-button
            class="service-refresh"
            type="text"
            shape="square"
            :loading="loading"
            :aria-label="$t('serviceConsole.refresh')"
            @click="loadList"
          >
            <template #icon><service-icon name="refresh" /></template>
          </a-button>
        </a-tooltip>
        <div
          v-if="!isMobile"
          class="service-view-switch"
          :class="{ 'is-list': viewMode === 'list' }"
          role="group"
          :aria-label="$t('client.services.viewMode')"
        >
          <button type="button" :aria-pressed="viewMode === 'grid'" @click="setViewMode('grid')">
            {{ $t('client.services.cardView') }}
          </button>
          <button type="button" :aria-pressed="viewMode === 'list'" @click="setViewMode('list')">
            {{ $t('client.services.listView') }}
          </button>
        </div>
      </div>
    </div>

    <nav v-if="catalogTypeTabs.length > 1" class="service-group-tabs" :aria-label="$t('client.services.productGroups')">
      <button
        v-for="tab in catalogTypeTabs"
        :key="tab.value"
        type="button"
        class="service-group-tab"
        :class="{ 'is-active': tab.value === filters.catalog_type }"
        :aria-current="tab.value === filters.catalog_type ? 'true' : undefined"
        @click="pickCategory(tab.value)"
      >
        <!-- 后端规范分组键选择 Arco 图标，未知键使用文字或缩写。 -->
        <span
          v-if="tab.icon && tab.fallbackText"
          class="service-group-tab__icon"
          :class="
            resolveServiceGroupIconComponent(tab.icon.icon_name)
              ? 'service-group-tab__icon--component'
              : 'service-group-tab__icon--text'
          "
          aria-hidden="true"
        >
          <component
            :is="resolveServiceGroupIconComponent(tab.icon.icon_name)"
            v-if="resolveServiceGroupIconComponent(tab.icon.icon_name)"
          />
          <template v-else>{{ tab.fallbackText }}</template>
        </span>
        <span class="service-group-tab__label">{{ tab.label }}</span>
        <span class="service-group-tab__count">{{ tab.count }}</span>
      </button>
    </nav>

    <section class="service-list-section" :class="{ 'is-list': !isMobile && viewMode === 'list' }">
      <a-alert v-if="listError && !loading" type="error" :title="listError">
        <template #action>
          <a-button type="outline" @click="loadList">{{ $t('serviceConsole.refresh') }}</a-button>
        </template>
      </a-alert>
      <data-state
        v-else
        :loading-text="$t('shared.state.loading')"
        :empty-text="$t('shared.state.empty')"
        :loading="loading"
        :empty="!list.length"
        :description="$t(hasListFilter ? 'client.services.noMatch' : 'client.services.empty')"
      >
        <template #default>
          <div v-if="isMobile || viewMode === 'grid'" class="service-card-grid">
            <article v-for="item in list" :key="item.id" class="service-row-card">
              <div class="service-row-head">
                <div class="service-system-icon">
                  <span v-if="isProvisioningService(item)" class="service-system-loader" aria-hidden="true">
                    <span class="service-system-loader__ring"></span>
                    <span class="service-system-loader__core"></span>
                  </span>
                  <cloud-icon v-else-if="isCdnCard(item)" class="service-system-icon__cloud" />
                  <img
                    v-else-if="shouldShowServiceOsIcon(item)"
                    :src="resolveServiceOsIcon(item)"
                    :alt="String(resolveServiceOsText(item) || resolveServiceName(item))"
                    class="service-system-icon__image"
                    @error="markServiceOsIconFailed(item)"
                  />
                  <span v-else class="service-system-icon__fallback">{{ resolveServiceMark(item) }}</span>
                </div>

                <div class="service-row-titleblock">
                  <div class="service-title-row">
                    <button
                      type="button"
                      class="service-name-button"
                      :title="resolveServiceName(item)"
                      @click="openDetail(item.id)"
                    >
                      {{ resolveServiceName(item) }}
                    </button>
                    <button
                      type="button"
                      class="service-remark-trigger"
                      :aria-label="item.remark ? $t('client.services.editRemark') : $t('client.services.addRemark')"
                      :title="item.remark || $t('client.services.addRemark')"
                      @click="openRemark(item)"
                    >
                      <service-icon name="edit" />
                    </button>
                  </div>
                  <div class="service-row-meta">
                    <span class="service-state" :data-tone="resolveServiceStatusTheme(item)">
                      {{ resolveRuntimeStatusLabel(item) }}
                    </span>
                    <span class="service-row-id">ID {{ item.id }}</span>
                  </div>
                </div>
                <div class="service-row-actions">
                  <a-button
                    size="small"
                    type="outline"
                    :aria-label="`${resolveServiceName(item)} ${$t('client.services.console')}`"
                    @click="openDetail(item.id)"
                  >
                    {{ $t('client.services.console') }}
                  </a-button>
                  <a-dropdown v-if="item.invoice?.id" trigger="click" @select="handleServiceAction('invoice', item)">
                    <a-button
                      size="small"
                      type="outline"
                      shape="square"
                      :aria-label="`${resolveServiceName(item)} ${$t('client.services.moreActionsAria')}`"
                    >
                      <template #icon><service-icon name="chevron-down" /></template>
                    </a-button>
                    <template #content>
                      <a-doption value="invoice">{{ $t('client.services.invoiceDetail') }}</a-doption>
                    </template>
                  </a-dropdown>
                </div>
              </div>
              <div class="service-row-body">
                <p v-if="item.remark || resolveServiceGroupPath(item)" class="service-description">
                  <span v-if="resolveServiceGroupPath(item)">{{ resolveServiceGroupPath(item) }}</span>
                  <span v-if="item.remark" :title="item.remark">{{ item.remark }}</span>
                </p>
                <p v-if="resolveSuspendedReason(item)" class="service-suspend-reason">
                  {{ resolveSuspendedReason(item) }}
                </p>
                <div v-if="isCdnCard(item)" class="service-spec-line">
                  <span v-if="resolveCdnSpec(item).nodes">{{
                    $t('client.services.nodeCount', { count: resolveCdnSpec(item).nodes })
                  }}</span>
                  <span v-if="resolveCdnSpec(item).region">
                    {{ $t('client.services.nodeRegion') }} {{ resolveCdnSpec(item).region }}
                  </span>
                  <span v-if="!hasCdnSpec(item)" class="service-spec-empty">{{
                    $t('client.services.cdnInstance')
                  }}</span>
                </div>
                <div v-else-if="isVirtualHostCard(item)" class="service-spec-line">
                  <span v-if="resolveVirtualHostSpec(item).webSpace">
                    {{ $t('client.services.webSpace') }} {{ resolveVirtualHostSpec(item).webSpace }}
                  </span>
                  <span v-if="resolveVirtualHostSpec(item).dbSpace">
                    {{ $t('client.services.database') }} {{ resolveVirtualHostSpec(item).dbSpace }}
                  </span>
                  <span v-if="resolveVirtualHostSpec(item).traffic">
                    {{ $t('client.services.monthlyTraffic') }} {{ resolveVirtualHostSpec(item).traffic }}
                  </span>
                  <span v-if="!hasVirtualHostSpec(item)" class="service-spec-empty">{{
                    $t('client.services.virtualHostInstance')
                  }}</span>
                </div>
                <div v-else class="service-spec-line">
                  <span>CPU {{ findListSpecValue(item, ['CPU', '核心']) }}</span>
                  <span>{{ $t('client.services.memory') }} {{ findListSpecValue(item, ['内存', 'RAM']) }}</span>
                  <span>{{ $t('client.services.bandwidth') }} {{ resolveListBandwidthText(item) }}</span>
                </div>

                <div class="service-ip-line">
                  <template v-if="isCdnCard(item)">
                    <span class="service-ip-label">{{ $t('client.services.traffic') }}</span>
                    {{ resolveListTrafficText(item) || '--' }}
                  </template>
                  <template v-else>
                    <span class="service-ip-label">
                      {{ $t(isVirtualHostCard(item) ? 'client.services.hostAccount' : 'client.services.publicIp') }}
                    </span>
                    <button
                      type="button"
                      class="service-ip-button"
                      :disabled="!connectionAddress(item)"
                      :title="connectionAddress(item) ? $t('client.services.copyTitle') : undefined"
                      @click="copyText(connectionAddress(item))"
                    >
                      {{ connectionAddress(item) || '--' }}
                      <service-icon v-if="connectionAddress(item)" name="file-copy" />
                    </button>
                    <button
                      v-if="!isCdnCard(item) && !isVirtualHostCard(item) && resolveListIps(item).length > 1"
                      type="button"
                      class="service-ip-more"
                      :title="$t('client.services.moreIpsHint', { count: resolveListIps(item).length })"
                      @click="openIpDialog(item)"
                    >
                      +{{ resolveListIps(item).length - 1 }}
                    </button>
                  </template>
                </div>
              </div>
              <footer class="service-row-foot">
                <div class="service-expire-line" :class="{ warning: isExpiringSoon(item.expires_at) }">
                  <span v-if="isCdnCard(item)">
                    {{ $t('client.services.billingCycleLabel') }}{{ resolveCdnBillingCycle(item) }}
                  </span>
                  <span v-if="!isCdnCard(item) || item.expires_at"
                    >{{ $t('client.services.expiresAtLabel')
                    }}{{ item.expires_at || $t('client.services.longTermValid') }}</span
                  >
                  <span v-if="Number(item.auto_renew) === 1" class="service-renew-indicator">{{
                    $t('client.services.autoRenew')
                  }}</span>
                </div>
                <button
                  v-if="canRenew(item)"
                  type="button"
                  class="service-renew-button"
                  @click="handleServiceAction('renew', item)"
                >
                  {{ $t('client.services.renewNow') }}
                  <service-icon name="chevron-down" />
                </button>
              </footer>
            </article>
          </div>

          <div v-else class="service-table-card">
            <a-table
              row-key="id"
              :data="list"
              :columns="columns"
              :pagination="false"
              :scroll="{ x: 974 }"
              :bordered="false"
              hoverable
            >
              <template #service="{ record }">
                <div class="service-table-service">
                  <div class="service-system-icon">
                    <cloud-icon v-if="isCdnCard(record)" class="service-system-icon__cloud" />
                    <img
                      v-else-if="shouldShowServiceOsIcon(record)"
                      :src="resolveServiceOsIcon(record)"
                      :alt="String(resolveServiceOsText(record) || resolveServiceName(record))"
                      class="service-system-icon__image"
                      @error="markServiceOsIconFailed(record)"
                    />
                    <span v-else class="service-system-icon__fallback">{{ resolveServiceMark(record) }}</span>
                  </div>
                  <div class="service-table-copy">
                    <div class="service-table-title-row">
                      <button
                        class="service-name-button"
                        type="button"
                        :title="resolveServiceName(record)"
                        @click="openDetail(record.id)"
                      >
                        {{ resolveServiceName(record) }}
                      </button>
                      <span class="service-row-id">ID {{ record.id }}</span>
                    </div>
                    <div class="service-table-meta">
                      <span>{{
                        resolveServiceGroupPath(record) ||
                        record.product?.group_name ||
                        record.product?.type_label ||
                        $t('client.services.cloudService')
                      }}</span>
                      <span class="service-table-meta__dot"></span>
                      <span :class="{ empty: !record.remark }">{{
                        record.remark || $t('client.services.noRemark')
                      }}</span>
                      <button
                        type="button"
                        class="service-remark-trigger"
                        :aria-label="$t('client.services.editRemark')"
                        @click="openRemark(record)"
                      >
                        <service-icon name="edit" />
                      </button>
                    </div>
                  </div>
                </div>
              </template>
              <template #specs="{ record }">
                <div v-if="isCdnCard(record)" class="service-table-specs">
                  <span v-if="resolveCdnSpec(record).nodes">{{
                    $t('client.services.nodeCount', { count: resolveCdnSpec(record).nodes })
                  }}</span>
                  <span v-if="resolveCdnSpec(record).region"
                    >{{ $t('client.services.nodeRegion') }} {{ resolveCdnSpec(record).region }}</span
                  >
                  <span v-if="!hasCdnSpec(record)" class="service-spec-empty">{{
                    $t('client.services.cdnInstance')
                  }}</span>
                </div>
                <div v-else-if="isVirtualHostCard(record)" class="service-table-specs">
                  <span v-if="resolveVirtualHostSpec(record).webSpace">
                    {{ $t('client.services.webSpace') }} {{ resolveVirtualHostSpec(record).webSpace }}
                  </span>
                  <span v-if="resolveVirtualHostSpec(record).dbSpace">
                    {{ $t('client.services.database') }} {{ resolveVirtualHostSpec(record).dbSpace }}
                  </span>
                  <span v-if="resolveVirtualHostSpec(record).traffic">
                    {{ $t('client.services.monthlyTraffic') }} {{ resolveVirtualHostSpec(record).traffic }}
                  </span>
                  <span v-if="!hasVirtualHostSpec(record)" class="service-spec-empty">{{
                    $t('client.services.virtualHostInstance')
                  }}</span>
                </div>
                <div v-else class="service-table-specs">
                  <span>CPU {{ findListSpecValue(record, ['CPU', '核心']) }}</span>
                  <span>{{ $t('client.services.memory') }} {{ findListSpecValue(record, ['内存', 'RAM']) }}</span>
                  <span>{{ $t('client.services.bandwidth') }} {{ resolveListBandwidthText(record) }}</span>
                </div>
              </template>
              <template #expires="{ record }">
                <span class="service-expire-line" :class="{ warning: isExpiringSoon(record.expires_at) }">
                  <span v-if="isCdnCard(record)">{{ resolveCdnBillingCycle(record) }}</span>
                  <span v-if="!isCdnCard(record) || record.expires_at">
                    {{ record.expires_at || $t('client.services.longTermValid') }}
                  </span>
                  <span v-if="Number(record.auto_renew) === 1" class="service-renew-indicator">{{
                    $t('client.services.autoRenew')
                  }}</span>
                </span>
              </template>
              <template #status="{ record }">
                <span class="service-state" :data-tone="resolveServiceStatusTheme(record)">
                  {{ resolveRuntimeStatusLabel(record) }}
                </span>
                <div v-if="resolveSuspendedReason(record)" class="service-suspend-reason">
                  {{ resolveSuspendedReason(record) }}
                </div>
              </template>
              <template #ip="{ record }">
                <span v-if="isCdnCard(record)" class="service-table-traffic">
                  {{ resolveListTrafficText(record) || '--' }}
                </span>
                <button
                  v-else
                  type="button"
                  class="service-ip-button"
                  :disabled="!connectionAddress(record)"
                  :title="connectionAddress(record) ? $t('client.services.copyTitle') : undefined"
                  @click="copyText(connectionAddress(record))"
                >
                  {{ connectionAddress(record) || '--' }}
                  <service-icon v-if="connectionAddress(record)" name="file-copy" />
                </button>
                <button
                  v-if="!isCdnCard(record) && !isVirtualHostCard(record) && resolveListIps(record).length > 1"
                  type="button"
                  class="service-ip-more"
                  :title="$t('client.services.moreIpsHint', { count: resolveListIps(record).length })"
                  @click="openIpDialog(record)"
                >
                  +{{ resolveListIps(record).length - 1 }}
                </button>
              </template>
              <template #operation="{ record }">
                <div class="service-table-actions">
                  <a-button size="small" type="text" @click="openDetail(record.id)">
                    {{ $t('client.services.console') }}
                  </a-button>
                  <a-button
                    v-if="canRenew(record)"
                    size="small"
                    type="text"
                    @click="handleServiceAction('renew', record)"
                  >
                    {{ $t('client.services.renewNow') }}
                  </a-button>
                  <a-dropdown
                    v-if="record.invoice?.id"
                    trigger="click"
                    @select="handleServiceAction('invoice', record)"
                  >
                    <a-button size="small" type="text">
                      {{ $t('client.services.more') }}<service-icon name="chevron-down" />
                    </a-button>
                    <template #content>
                      <a-doption value="invoice">{{ $t('client.services.invoiceDetail') }}</a-doption>
                    </template>
                  </a-dropdown>
                </div>
              </template>
            </a-table>
          </div>
        </template>
      </data-state>
    </section>

    <div v-if="total > 0" class="service-pagination">
      <a-pagination
        v-model:current="filters.page"
        v-model:page-size="filters.page_size"
        :page-size-options="[10, 20, 50]"
        :total="total"
        show-total
        show-page-size
        @change="loadList"
        @page-size-change="handlePageSizeChange"
      />
    </div>

    <a-modal
      v-model:visible="renewVisible"
      :title="$t('client.services.renewTitle')"
      width="min(544px, calc(100vw - 32px))"
      unmount-on-close
      role="dialog"
      aria-modal="true"
      :aria-label="$t('client.services.renewTitle')"
      :mask-closable="false"
      :ok-text="$t('client.services.renewCreateInvoice')"
      :cancel-text="$t('client.services.renewCancel')"
      :ok-loading="renewSubmitting"
      :on-before-ok="submitRenew"
      :ok-button-props="{ disabled: !renewForm.billing_cycle || renewPreviewLoading }"
    >
      <loading-state :loading="renewPreviewLoading" :text="$t('client.services.renewLoading')" compact>
        <template v-if="renewData">
          <div class="renew-summary-card">
            <div class="renew-summary-row">
              <span>{{ $t('client.services.renewServiceLabel') }}</span>
              <strong>{{ resolveServiceName(renewTarget) }}</strong>
            </div>
            <div class="renew-summary-row">
              <span>{{ $t('client.services.renewCurrentExpiresLabel') }}</span>
              <strong>{{ renewData.expires_at || '--' }}</strong>
            </div>
            <div class="renew-summary-row">
              <span>{{ $t('client.services.renewAutoRenewLabel') }}</span>
              <strong>{{
                Number(renewData.auto_renew) === 1 ? $t('client.services.enabled') : $t('client.services.disabled')
              }}</strong>
            </div>
          </div>

          <a-radio-group
            v-model="renewForm.billing_cycle"
            class="renew-cycle-group"
            type="button"
            @change="handleRenewCycleChange"
          >
            <a-radio v-for="cycle in renewData.cycles || []" :key="cycle.billing_cycle" :value="cycle.billing_cycle">
              {{ cycle.billing_cycle_label }} · ￥{{ formatMoney(cycle.amount) }}
            </a-radio>
          </a-radio-group>

          <div v-if="availableRenewCoupons.length" class="renew-coupon-row">
            <span>{{ $t('client.services.renewCouponLabel') }}</span>
            <a-select
              v-model:popup-visible="selectPopups.coupon"
              :model-value="renewForm.user_coupon_id || undefined"
              allow-clear
              :placeholder="$t('client.services.renewCouponPlaceholder')"
              role="combobox"
              :aria-label="$t('client.services.renewCouponPlaceholder')"
              :aria-expanded="Boolean(selectPopups.coupon)"
              @change="handleRenewCouponChange"
            >
              <a-option
                v-for="coupon in availableRenewCoupons"
                :key="coupon.id"
                :label="`${coupon.name} · ${coupon.discount_label}`"
                :value="coupon.id"
                role="option"
                :aria-selected="String((renewForm.user_coupon_id || undefined) ?? '') === String(coupon.id ?? '')"
              />
            </a-select>
          </div>

          <div class="renew-total-line">
            <span>{{ $t('client.services.renewTotalLabel') }}</span>
            <strong>￥{{ selectedRenewAmount }}</strong>
          </div>
        </template>

        <a-empty v-else :description="$t('client.services.noRenewCycle')" />
      </loading-state>
    </a-modal>

    <a-modal
      v-model:visible="remarkVisible"
      :title="$t('client.services.remarkTitle')"
      width="min(448px, calc(100vw - 32px))"
      unmount-on-close
      role="dialog"
      aria-modal="true"
      :aria-label="$t('client.services.remarkTitle')"
      :mask-closable="false"
      :ok-text="$t('client.services.saveRemark')"
      :cancel-text="$t('client.services.remarkCancel')"
      :ok-loading="remarkSubmitting"
      :on-before-ok="submitRemark"
    >
      <a-textarea
        v-model="remarkForm.remark"
        :auto-size="{ minRows: 4, maxRows: 6 }"
        :max-length="120"
        :placeholder="$t('client.services.remarkPlaceholder')"
      />
    </a-modal>

    <!-- 多 IP 实例的完整地址列表：卡片与表格默认只显示主 IP，其余在这里逐条可复制 -->
    <a-modal
      v-model:visible="ipDialogVisible"
      :title="ipDialogTitle"
      width="min(24rem, calc(100vw - 2rem))"
      unmount-on-close
      role="dialog"
      aria-modal="true"
      :aria-label="ipDialogTitle"
    >
      <div class="ip-dialog-list">
        <div v-for="(ip, index) in ipDialogItems" :key="ip" class="ip-dialog-item">
          <strong>{{ ip }}</strong>
          <a-tag v-if="index === 0" size="small" color="arcoblue">{{ $t('client.services.ipPrimaryTag') }}</a-tag>
          <a-button size="small" type="text" :aria-label="$t('serviceConsole.copyIp', { ip })" @click="copyText(ip)">
            {{ $t('client.services.copyTitle') }}
          </a-button>
        </div>
      </div>
      <template #footer>
        <a-button v-if="ipDialogItems.length > 1" type="outline" @click="copyIpList">{{
          $t('serviceConsole.copyAll')
        }}</a-button>
        <a-button type="primary" @click="ipDialogVisible = false">{{ $t('client.services.close') }}</a-button>
      </template>
    </a-modal>
  </section>
</template>
<script setup lang="ts">
import type { TableColumnData, TableData } from '@arco-design/web-vue';
import {
  IconApps,
  IconCloud as CloudIcon,
  IconDesktop,
  IconHome,
  IconLink,
  IconLock,
  IconPublic,
  IconRobot,
  IconStorage,
  IconTags,
  IconTool,
} from '@arco-design/web-vue/es/icon';
import { billingCycleLabel } from '@shared/billingCycle';
import type { Component } from 'vue';
import { computed, reactive, shallowRef, triggerRef } from 'vue';

import DataState from '@/components/state/DataState.vue';
import LoadingState from '@/components/state/LoadingState.vue';
import { useDeviceLayout } from '@/composables/useDeviceLayout';
import { resolveServiceName } from '@/domains/services/serviceName';
import {
  findListSpecValue,
  formatMoney,
  isCdnListItem,
  isExpiringSoon,
  isProvisioningService,
  isVirtualHostListItem,
  resolveListBandwidthText,
  resolveListCdnSpecText,
  resolveListHostAccountText,
  resolveListTrafficText,
  resolveListVirtualHostSpecText,
  resolveRuntimeStatusLabel,
  resolveServiceGroupPath,
  resolveServiceMark,
  resolveServiceOsIcon,
  resolveServiceOsText,
  resolveServiceStatusTheme,
  resolveSuspendedReason,
  useServiceCenter,
} from '@/domains/services/useServiceCenter';
import { t } from '@/locales';
import { openPublicProducts } from '@/utils/publicSite';

import ServiceIcon from './ServiceIcon.vue';

const { isMobile } = useDeviceLayout();

const {
  loading,
  listError,
  list,
  total,
  filters,
  viewMode,
  renewVisible,
  renewPreviewLoading,
  renewSubmitting,
  renewTarget,
  renewData,
  remarkVisible,
  remarkSubmitting,
  renewForm,
  remarkForm,
  statusOptions,
  catalogTypeOptions,
  catalogTypeTabs,
  pickCategory,
  selectedRenewAmount,
  availableRenewCoupons,
  loadList,
  handleSearch,
  clearExpiryFilter,
  handlePageSizeChange,
  setViewMode,
  openDetail,
  handleRenewCycleChange,
  handleRenewCouponChange,
  submitRenew,
  openRemark,
  submitRemark,
  copyText,
  handleServiceAction,
} = useServiceCenter();

const hasListFilter = computed(() =>
  Boolean(
    filters.keyword.trim() ||
    filters.catalog_type ||
    filters.auto_renew ||
    filters.quick_filter ||
    (filters.status !== '' && filters.status !== statusOptions.value[0]?.value),
  ),
);

/** 后端的规范业务分组键保持不变，仅由本端选择真实 Arco 图标。 */
const serviceGroupIcons: Record<string, Component> = {
  server: IconDesktop,
  cloud: CloudIcon,
  internet: IconPublic,
  'control-platform': IconRobot,
  'component-grid': IconApps,
  desktop: IconDesktop,
  'hard-disk-storage': IconStorage,
  'data-base': IconStorage,
  link: IconLink,
  'lock-on': IconLock,
  building: IconHome,
  tools: IconTool,
  shop: IconTags,
};

function resolveServiceGroupIconComponent(name: string | undefined) {
  return name && Object.hasOwn(serviceGroupIcons, name) ? serviceGroupIcons[name] : undefined;
}

function changeStatusFilter(value: unknown) {
  filters.status = typeof value === 'number' ? value : String(value ?? '');
  clearExpiryFilter();
}

function changeAutoRenewFilter(value: unknown) {
  filters.auto_renew = String(value ?? '');
  clearExpiryFilter();
}

const failedServiceOsIconKeys = shallowRef(new Set<string>());

/*
 * 多 IP 展示。
 *
 * 列表接口的 upstream 只给 dedicated_ip + assigned_ips 两个字段，
 * 卡片与表格默认只显示主 IP，多 IP 实例（常见于 IPv6 段、额外 IPv4）
 * 其余的地址此前在列表里完全看不到。这里把两者合并成完整列表：
 * 主 IP 排第一，去重，丢掉空值与占位符 '--'。
 */
const ipDialogVisible = shallowRef(false);
const ipDialogItems = shallowRef<string[]>([]);
const ipDialogTitle = shallowRef('');

function resolveListIps(item: Record<string, any>): string[] {
  const upstream = item?.upstream || {};
  const candidates: unknown[] = [
    upstream.dedicated_ip,
    ...(Array.isArray(upstream.assigned_ips) ? upstream.assigned_ips : []),
  ];
  const result: string[] = [];

  for (const candidate of candidates) {
    const ip = String(candidate ?? '').trim();

    if (ip === '' || ip === '--' || result.includes(ip)) {
      continue;
    }

    result.push(ip);
  }

  return result;
}

function openIpDialog(item: Record<string, any>) {
  ipDialogItems.value = resolveListIps(item);
  ipDialogTitle.value = resolveServiceName(item) || t('client.services.publicIp');
  ipDialogVisible.value = true;
}

function copyIpList() {
  // 一行一个，方便直接贴进 ping / ssh 脚本
  copyText(ipDialogItems.value.join('\n'));
}

function resolveServiceIconKey(item: Record<string, any>) {
  return `${item?.id || ''}:${resolveServiceOsText(item)}`;
}

/** CDN 卡片：摘要行与底部流量都走CDN 语义，不展示 CPU / 内存 / 公网 IP */
function isCdnCard(item: Record<string, any>) {
  return isCdnListItem(item);
}

function resolveCdnSpec(item: Record<string, any>) {
  return resolveListCdnSpecText(item);
}

function hasCdnSpec(item: Record<string, any>) {
  const spec = resolveListCdnSpecText(item);
  return Boolean(spec.nodes || spec.region);
}

function shouldShowServiceOsIcon(item: Record<string, any>) {
  // CDN / 虚拟主机没有操作系统概念，上游可能回填宿主OS，一律不显示 OS 图标
  if (isCdnListItem(item) || isVirtualHostListItem(item)) return false;
  return Boolean(resolveServiceOsIcon(item)) && !failedServiceOsIconKeys.value.has(resolveServiceIconKey(item));
}

function isVirtualHostCard(item: Record<string, any>) {
  return isVirtualHostListItem(item);
}

function resolveVirtualHostSpec(item: Record<string, any>) {
  return resolveListVirtualHostSpecText(item);
}

/**
 * 实例列表展示「网页空间 / 数据库 / 月流量」，空态只按这三个字段判断。
 * domains 不在列表展示，不能单独撑起「有规格」，否则会出现既无内容也无占位的留白。
 */
function hasVirtualHostSpec(item: Record<string, any>) {
  const spec = resolveListVirtualHostSpecText(item);
  return Boolean(spec.webSpace || spec.dbSpace || spec.traffic);
}

function markServiceOsIconFailed(item: Record<string, any>) {
  // 原地 add + triggerRef，避免每次失败都克隆整个 Set 触发所有卡片重渲染
  failedServiceOsIconKeys.value.add(resolveServiceIconKey(item));
  triggerRef(failedServiceOsIconKeys);
}

function connectionAddress(item: TableData) {
  const value = isVirtualHostCard(item) ? resolveListHostAccountText(item) : item.upstream?.dedicated_ip;
  return value && value !== '--' ? String(value) : '';
}

const columns = computed<TableColumnData[]>(() => [
  { dataIndex: 'service', slotName: 'service', title: t('client.services.service'), minWidth: 230 },
  { dataIndex: 'status', slotName: 'status', title: t('common.status'), width: 108 },
  { dataIndex: 'specs', slotName: 'specs', title: t('client.services.specSummary'), minWidth: 154 },
  { dataIndex: 'ip', slotName: 'ip', title: t('client.services.ipTraffic'), minWidth: 160 },
  { dataIndex: 'expires', slotName: 'expires', title: t('client.services.expiresAt'), minWidth: 154 },
  { dataIndex: 'operation', slotName: 'operation', title: t('common.action'), width: 168, fixed: 'right' },
]);

function canRenew(item: { billing_cycle?: unknown }) {
  return resolveBillingCycleValue(item) !== 'ontrial';
}

function resolveCdnBillingCycle(item: TableData) {
  if (item.billing_cycle_label) return item.billing_cycle_label;
  const cycle = resolveBillingCycleValue(item);
  return cycle === 'ontrial' ? t('client.services.trialMachine') : billingCycleLabel(cycle, '--');
}

/** 取归一后的计费周期原始值（不取 label，label 已被本地化成中文） */
function resolveBillingCycleValue(item: Record<string, any>) {
  return String(item?.billing_cycle || '')
    .trim()
    .toLowerCase();
}

const selectPopups = reactive<Record<string, boolean>>({});
</script>
<style scoped lang="less">
.client-services {
  --service-action-height: 30px;

  container: service-page / inline-size;
  min-width: 0;
  display: flex;
  flex-direction: column;
}

.client-page-heading {
  margin-bottom: var(--fs-content-inset);
}

.service-toolbar,
.service-toolbar-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.service-toolbar {
  flex-wrap: wrap;
  margin-bottom: 26px;
}

.service-buy-button.arco-btn {
  min-height: var(--service-action-height);
  height: var(--service-action-height);
  padding: 0 20px;
  color: var(--fs-nav-on-accent);
  background: var(--fs-nav-accent);
  border: 1px solid var(--fs-nav-accent);
  box-shadow: 0 2px rgb(0 82 217 / 5%);
  font: inherit;

  &:hover {
    background: var(--fs-nav-accent-hover);
    border-color: var(--fs-nav-accent-hover);
  }
}

.service-filter-bar {
  display: grid;
  flex: 1 1 504px;
  grid-template-columns: minmax(182px, 202px) 132px minmax(166px, 390px);
  justify-content: end;
  gap: 8px;
  min-width: 0;

  :deep(.service-filter-bar__catalog) {
    display: none;
  }

  :deep(.arco-input-wrapper),
  :deep(.arco-select-view) {
    min-width: 0;
    min-height: var(--service-action-height);
    height: var(--service-action-height);
    padding-inline: 12px;
  }

  :deep(.arco-input::placeholder) {
    color: var(--fs-nav-muted-icon);
  }
}

.service-filter-bar__submit,
.service-remark-trigger,
.service-name-button,
.service-ip-button,
.service-renew-button,
.service-view-switch button {
  min-width: 0;
  min-height: 0;
  padding: 0;
  border: 0;
  background: transparent;
  color: inherit;
  cursor: pointer;
  font: inherit;
  transition: color 0.3s ease-in-out;

  &:enabled:hover {
    color: var(--fs-nav-accent);
  }
  &:focus-visible {
    outline: 2px solid var(--fs-nav-accent);
  }
}

.service-filter-bar__submit,
.service-remark-trigger {
  display: grid;
  flex: none;
  place-items: center;
  width: 30px;
  height: 24px;
  color: var(--fs-nav-placeholder);
}

.service-filter-bar__submit {
  height: calc(var(--service-action-height) - 2px);
  margin-inline: -7px;
  color: var(--fs-nav-ink);
}

.service-toolbar-actions {
  margin-left: auto;
  flex: none;
}

.service-refresh.arco-btn {
  width: var(--service-action-height);
  height: var(--service-action-height);
  min-height: var(--service-action-height);
  padding: 0;
  color: var(--fs-nav-ink);

  &:hover {
    color: var(--fs-nav-accent);
    background: var(--fs-nav-surface);
  }
}

.service-view-switch {
  position: relative;
  overflow: hidden;
  display: grid;
  grid-template-columns: repeat(2, 1fr);
  padding: 2px;
  border: 1px solid var(--fs-nav-rule);
  border-radius: 100px;
  background: var(--fs-nav-surface);

  &::before {
    position: absolute;
    content: '';
    inset: 2px auto 2px 2px;
    width: calc(50% - 2px);
    border-radius: inherit;
    background: var(--fs-nav-accent);
    transition: left 0.4s cubic-bezier(0.54, 1.85, 0.5, 1);
  }

  &.is-list::before {
    left: 50%;
  }

  button {
    position: relative;
    min-width: 44px;
    min-height: 22px;
    padding-inline: 6px;
    color: var(--fs-nav-secondary);
    border-radius: inherit;
    line-height: 17px;

    &:focus-visible {
      outline-offset: -2px;
    }

    &[aria-pressed='true'],
    &[aria-pressed='true']:hover {
      color: var(--fs-nav-on-accent);
    }
  }
}

.service-group-tabs {
  display: flex;
  overflow-x: auto;
  background: var(--color-fill-3);
  scrollbar-width: thin;
}

.service-group-tab {
  display: inline-flex;
  flex: none;
  justify-content: center;
  align-items: center;
  min-width: 150px;
  max-width: 100%;
  height: 45px;
  padding: 0 12px;
  border: 0;
  background: transparent;
  color: var(--fs-nav-secondary);
  font: 400 14px / 22px var(--fs-nav-font);
  cursor: pointer;
  white-space: nowrap;
  transition:
    background-color 0.2s ease,
    color 0.2s ease;

  &:hover {
    color: var(--fs-nav-accent);
  }
  &:focus-visible {
    outline: 2px solid var(--fs-nav-accent);
    outline-offset: -2px;
  }

  &.is-active {
    background: var(--fs-nav-surface);
    color: var(--fs-nav-ink);
    font-weight: 600;
  }
}

.service-group-tab__label {
  overflow: hidden;
  text-overflow: ellipsis;
}

.service-group-tab__icon {
  display: grid;
  flex: none;
  place-items: center;
  min-width: 20px;
  height: 20px;
  margin-right: 8px;
  font-size: 18px;
}

.service-group-tab__icon--text {
  font-size: 11px;
  font-weight: 600;
}

.service-group-tab__count {
  margin-left: 2px;
}

.service-group-tabs + .service-list-section:not(.is-list) {
  margin-top: 20px;
}

.service-list-section {
  min-width: 0;

  :deep(.arco-empty),
  :deep(.loading-state) {
    padding-block: 48px;
    background: var(--fs-nav-surface);
  }
}

.service-table-card,
.service-row-card {
  min-width: 0;
  background: var(--fs-nav-surface);
  box-shadow: var(--fs-panel-shadow);
}

.service-card-grid {
  display: grid;
  // 宽屏最多三列，实例不足一行时平分剩余空间。
  grid-template-columns: repeat(auto-fit, minmax(min(100%, max(310px, calc((100% - 40px) / 3))), 1fr));
  gap: 20px;
}

.service-row-card {
  display: flex;
  flex-direction: column;
  transition: box-shadow 0.3s ease-in;

  &:hover {
    box-shadow: 0 4px 12px rgb(0 0 0 / 10%);
  }
}

.service-row-head {
  display: flex;
  align-items: center;
  gap: 16px;
  padding: 20px 24px 0;
}

.service-system-icon {
  display: grid;
  flex: none;
  place-items: center;
  width: 32px;
  height: 32px;
  overflow: hidden;
  color: var(--fs-nav-accent);
  font-size: 14px;
  font-weight: 600;
}

.service-system-icon__image,
.service-system-icon__cloud {
  width: 100%;
  height: 100%;
  object-fit: contain;
}

.service-system-loader {
  position: relative;
  width: 28px;
  height: 28px;
}

.service-system-loader__ring,
.service-system-loader__core {
  position: absolute;
  inset: 0;
  border-radius: 50%;
}

.service-system-loader__ring {
  border: 3px solid var(--fs-nav-selected);
  border-top-color: var(--fs-nav-accent);
  animation: service-loader-spin 1.2s linear infinite;
}

.service-system-loader__core {
  inset: 7px;
  background: var(--fs-nav-selected);
}

.service-row-titleblock,
.service-table-copy {
  flex: 1;
  min-width: 0;
}

.service-title-row,
.service-row-meta,
.service-description,
.service-ip-line,
.service-row-foot,
.service-table-title-row,
.service-table-meta,
.service-table-actions {
  display: flex;
  align-items: center;
  gap: 4px;
}

.service-name-button {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  text-align: left;
  max-width: 100%;
  color: var(--fs-nav-ink);
  font: 600 15px / 24px var(--fs-nav-font);
}

.service-row-meta {
  min-height: 22px;
  gap: 2px 10px;
  flex-wrap: wrap;
  margin-top: 2px;
}

.service-state {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  color: var(--fs-nav-ink);
  line-height: 20px;

  &::before {
    content: '';
    box-sizing: border-box;
    flex: 0 0 10px;
    height: 10px;
    border-radius: 50%;
    border: 2px solid var(--fs-nav-accent);
  }

  &[data-tone='success']::before {
    border-color: #0cbf5b;
  }
  &[data-tone='warning']::before {
    border-color: rgb(var(--warning-6));
  }
  &[data-tone='danger']::before {
    border-color: rgb(var(--danger-6));
  }
}

.service-row-id,
.service-ip-label,
.service-spec-empty {
  color: var(--fs-nav-placeholder);
}

.service-row-actions {
  display: flex;
  flex: none;
  gap: 10px;
  align-self: flex-start;

  .arco-btn {
    height: 26px;
    min-height: 26px;
    padding: 0 11px;
    background: var(--fs-nav-surface);
    color: var(--fs-nav-ink);
    border: 1px solid var(--fs-nav-rule);
    font: inherit;

    &:hover {
      color: var(--fs-nav-accent);
      border-color: currentColor;
    }
  }

  .arco-btn-only-icon {
    width: 26px;
    padding: 0;
  }
}

.service-row-body {
  flex: 1;
  min-width: 0;
  padding: 16px 24px 20px;
  overflow-wrap: anywhere;
}

.service-suspend-reason,
.service-description {
  gap: 10px;
  margin: 0 0 8px;
  color: var(--fs-nav-secondary);
}

.service-description span {
  min-width: 0;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.service-spec-line {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 16px;
  line-height: 20px;
}

.service-ip-line {
  flex-wrap: wrap;
  gap: 4px 8px;
  margin-top: 8px;
  min-height: 22px;
}

.service-ip-button,
.service-renew-button {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  max-width: 100%;
  overflow-wrap: anywhere;
  line-height: 20px;
  text-align: left;

  svg {
    flex: none;
  }
}

.service-ip-button {
  svg {
    color: var(--fs-nav-placeholder);
  }
  &:hover svg {
    color: inherit;
  }
  &:disabled {
    cursor: default;
    color: var(--fs-nav-placeholder);
  }
}

.service-row-foot {
  justify-content: space-between;
  padding: 14px 24px;
  border-top: 1px solid var(--fs-nav-rule);
  gap: 10px;
}

.service-expire-line {
  display: flex;
  flex-wrap: wrap;
  gap: 2px 8px;
  min-width: 0;
  overflow-wrap: anywhere;

  &.warning {
    color: rgb(var(--warning-6));
  }
}

.service-renew-indicator {
  color: rgb(var(--success-6));
}

.service-renew-button {
  flex: none;
  color: var(--fs-nav-secondary);
  svg {
    transform: rotate(-90deg);
  }
}

.service-table-card {
  overflow: hidden;

  :deep(.arco-table-td) {
    vertical-align: top;
  }
  :deep(.arco-table-td .arco-table-cell) {
    overflow-wrap: anywhere;
  }

  .service-name-button {
    color: var(--fs-nav-accent);
    font: inherit;
    &:hover {
      text-decoration: underline;
    }
  }

  .service-system-icon {
    width: 20px;
    height: 20px;
    font-size: 10px;
  }

  .service-remark-trigger {
    width: 18px;
    height: 18px;
  }
  .service-state {
    line-height: 18px;
  }
  .service-suspend-reason {
    margin: 4px 0 0;
  }
}

.service-table-service {
  display: flex;
  align-items: flex-start;
  gap: 8px;
}

.service-table-title-row,
.service-table-meta {
  flex-wrap: wrap;
}

.service-table-meta {
  color: var(--fs-nav-secondary);
  span.empty {
    color: var(--fs-nav-placeholder);
  }
}

.service-table-meta__dot {
  width: 3px;
  height: 3px;
  background: var(--fs-nav-muted-icon);
  border-radius: 50%;
}

.service-table-specs {
  display: grid;
}

.service-table-actions {
  flex-wrap: wrap;
  gap: 8px;

  .arco-btn {
    height: 20px;
    min-height: 20px;
    padding: 0;
    color: var(--fs-nav-accent);
    background: transparent;
    border: 0;
    font: inherit;

    &:hover {
      text-decoration: underline;
    }
  }
}

.service-pagination {
  display: flex;
  justify-content: flex-end;
  margin-top: 20px;
  overflow-x: auto;

  :deep(.arco-pagination) {
    font-size: 12px;
    color: var(--fs-nav-secondary);
  }
}

.renew-summary-card {
  display: grid;
  gap: 8px;
  padding: 16px 16px;
  background: var(--color-fill-2);
  border: thin solid var(--color-border-2);
  border-radius: var(--border-radius-medium);
}

.renew-summary-row,
.renew-total-line,
.renew-coupon-row {
  display: flex;
  gap: 8px;
  align-items: center;
  justify-content: space-between;

  span {
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 1.5;
  }

  strong {
    color: var(--color-text-1);
    font-size: 14px;
    line-height: 1.5;
  }
}

.renew-cycle-group {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 16px;
}

.renew-coupon-row,
.renew-total-line {
  margin-top: 16px;
}

@keyframes service-loader-spin {
  to {
    transform: rotate(360deg);
  }
}

@container service-page (min-width: 970px) and (max-width: 1139px) {
  .service-row-head {
    gap: 10px;
    padding-inline: 16px;
  }
  .service-row-body,
  .service-row-foot {
    padding-inline: 16px;
  }
}

@container service-page (max-width: 960px) {
  .service-pagination {
    justify-content: flex-start;
  }
}

@container service-page (max-width: 767px) {
  .service-toolbar {
    margin-bottom: 12px;
  }

  .service-filter-bar {
    order: 1;
    flex-basis: 100%;
    grid-template-columns: repeat(2, minmax(0, 1fr));

    :deep(.service-filter-bar__catalog) {
      display: inline-flex;
    }
  }

  .service-filter-bar__search,
  .service-filter-bar :deep(.service-status-filter) {
    grid-column: 1 / -1;
  }
  .service-filter-bar__search {
    grid-row: 1;
  }
  .service-group-tabs {
    display: none;
  }
  .service-group-tabs + .service-list-section:not(.is-list) {
    margin-top: 0;
  }
}

@media (width <= 768px), (pointer: coarse) {
  .client-services {
    --service-action-height: 44px;
  }

  .service-filter-bar__submit,
  .service-remark-trigger,
  .service-row-actions .arco-btn,
  .service-name-button,
  .service-ip-button,
  .service-renew-button,
  .service-view-switch button {
    min-height: 44px;
  }

  .service-filter-bar__submit,
  .service-remark-trigger,
  .service-row-actions .arco-btn-only-icon {
    width: 44px;
  }

  .service-filter-bar__submit {
    margin-inline: -12px;
  }
}

@media (width <= 768px) {
  .service-card-grid {
    gap: 12px;
  }
  .service-row-head {
    gap: 8px;
    padding: 12px 12px 0;
  }
  .service-row-body {
    padding: 12px;
  }
  .service-row-foot {
    padding: 4px 12px;
  }
  .service-row-meta {
    margin-top: 0;
  }
  .service-row-actions {
    gap: 4px;
  }
  .service-row-actions .arco-btn {
    padding-inline: 8px;
  }
  .service-name-button {
    white-space: normal;
    overflow-wrap: anywhere;
  }

  .renew-summary-row,
  .renew-total-line,
  .renew-coupon-row {
    align-items: flex-start;
    flex-direction: column;
  }
}

@media (prefers-reduced-motion: reduce) {
  .service-view-switch::before,
  .service-view-switch button,
  .service-row-card,
  .service-group-tab {
    transition: none;
  }

  .service-system-loader__ring {
    animation: none;
  }
}

.service-ip-more {
  min-width: 2.25rem;
  min-height: 2.25rem;
  margin-inline-start: 0.25rem;
  padding: 0 0.5rem;
  color: rgb(var(--primary-6));
  font: inherit;
  font-weight: 600;
  background: transparent;
  border: 1px solid rgb(var(--primary-6) / 45%);
  border-radius: var(--border-radius-small);
  cursor: pointer;
}

.service-ip-more:hover {
  background: rgb(var(--primary-6) / 8%);
}

.ip-dialog-list {
  display: grid;
  gap: 8px;
}

.ip-dialog-item {
  display: flex;
  align-items: center;
  gap: 8px;
  justify-content: space-between;
  padding: 10px 12px;
  background: var(--color-fill-1);
  border: 1px solid var(--color-border-2);
  border-radius: var(--border-radius-medium);
  overflow-wrap: anywhere;
}

.ip-dialog-item strong {
  flex: 1;
  min-width: 0;
  font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
  font-size: 13px;
}
</style>
