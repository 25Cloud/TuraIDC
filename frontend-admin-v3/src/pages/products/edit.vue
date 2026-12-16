<template>
  <div class="product-edit-page">
    <div class="product-edit-toolbar">
      <t-button variant="text" @click="goBack">
        <template #icon><chevron-left-icon /></template>
        {{ $t('products.edit.backToCatalog') }}
      </t-button>
      <h2>{{ isEdit ? $t('products.catalog.editProduct') : $t('products.catalog.addProduct') }}</h2>
    </div>

    <div class="product-edit-card">
      <div class="product-edit-layout">
        <aside class="product-edit-nav">
          <button
            v-for="(section, index) in sections"
            :key="section.key"
            type="button"
            class="product-edit-nav-item"
            :class="[{ 'is-active': activeSection === section.key }]"
            :aria-current="activeSection === section.key ? 'step' : undefined"
            @click="activeSection = section.key"
          >
            <span class="product-edit-nav-index">{{ index + 1 }}</span>
            <span class="product-edit-nav-copy">
              <strong>{{ section.label }}</strong>
              <span>{{ section.description }}</span>
            </span>
          </button>
        </aside>

        <div class="product-edit-main">
          <t-form ref="formRef" class="product-edit-form" :data="form" :rules="rules" label-width="96px">
            <!-- 详情 -->
            <section v-show="activeSection === 'basic'" class="product-edit-section">
              <h3 class="product-edit-section-title">{{ $t('products.edit.sectionBasic') }}</h3>
              <div class="product-edit-grid">
                <t-form-item :label="$t('products.catalog.productName')" name="display_name">
                  <t-input v-model="form.display_name" />
                </t-form-item>
                <t-form-item :label="$t('products.catalog.belongingCategory')" name="selected_product_group_key">
                  <t-cascader
                    v-model="form.selected_product_group_key"
                    :options="categoryCascaderOptions"
                    :keys="{ value: 'option_key', label: 'label', children: 'children' }"
                    value-mode="onlyLeaf"
                    filterable
                    clearable
                    :placeholder="$t('products.edit.selectCategoryPlaceholder')"
                  />
                </t-form-item>
                <t-form-item :label="$t('products.catalog.status')" name="status">
                  <t-switch v-model="form.status" :custom-value="[1, 0]" />
                </t-form-item>
                <t-form-item :label="$t('products.edit.consolePanel')" name="console_template">
                  <div class="product-edit-console-template-field">
                    <t-select v-model="form.console_template">
                      <t-option :label="$t('products.edit.consoleCompute')" value="compute" />
                      <t-option :label="$t('products.edit.consolePortMapping')" value="port_mapping" />
                      <t-option :label="$t('products.edit.consoleCdn')" value="cdn" />
                      <t-option :label="$t('products.edit.consoleVirtualHost')" value="virtualhost" />
                    </t-select>
                    <span>{{ $t('products.edit.consolePanelHint') }}</span>
                  </div>
                </t-form-item>
                <t-form-item :label="$t('products.catalog.discountGroup')" name="product_discount_group_id">
                  <t-select
                    v-model="form.product_discount_group_id"
                    clearable
                    filterable
                    :placeholder="$t('products.edit.discountGroupPlaceholder')"
                    :loading="discountGroupLoading"
                  >
                    <t-option
                      v-for="item in discountGroupOptions"
                      :key="item.id"
                      :label="`${item.name || item.code || item.id}${item.min_discount_rate !== undefined ? $t('products.catalog.minDiscountRateSuffix', { rate: item.min_discount_rate }) : ''}`"
                      :value="item.id"
                    />
                  </t-select>
                </t-form-item>
                <t-form-item :label="$t('products.edit.stockLabel')" name="stock">
                  <t-input-number v-model="form.stock" :min="-1" style="width: 100%" />
                  <span class="product-edit-field-hint">{{ $t('products.edit.stockHint') }}</span>
                </t-form-item>
                <t-form-item :label="$t('products.edit.allowQtyLabel')" name="allow_qty">
                  <div class="product-edit-switch-line">
                    <t-switch v-model="form.allow_qty" :custom-value="[1, 0]" />
                    <span class="product-edit-field-hint">{{ $t('products.edit.allowQtyHint') }}</span>
                  </div>
                </t-form-item>
                <t-form-item :label="$t('products.edit.sortOrderLabel')" name="sort_order">
                  <t-input-number v-model="form.sort_order" :min="0" :max="999999" style="width: 100%" />
                </t-form-item>
              </div>

              <!-- 试用：前台购买页会多出「试用 N 天」的周期按钮，卡片也会显示试用价 -->
              <div class="product-edit-trial-block">
                <div class="product-edit-trial-head">
                  <strong>{{ $t('products.edit.trialTitle') }}</strong>
                  <t-switch v-model="form.trial_enabled" :custom-value="[1, 0]" />
                </div>
                <p class="product-edit-trial-hint">{{ $t('products.edit.trialHint') }}</p>
                <div v-if="form.trial_enabled" class="product-edit-grid">
                  <t-form-item :label="$t('products.edit.trialDays')" name="trial_days">
                    <t-input-number v-model="form.trial_days" :min="1" :max="365" style="width: 100%" />
                  </t-form-item>
                  <t-form-item :label="$t('products.edit.trialPrice')" name="trial_price">
                    <t-input-number v-model="form.trial_price" :min="0" style="width: 100%" />
                  </t-form-item>
                  <t-form-item :label="$t('products.edit.trialUnit')" name="trial_cycle_type">
                    <t-select v-model="form.trial_cycle_type">
                      <t-option :label="$t('products.edit.trialUnitDay')" value="day" />
                      <t-option :label="$t('products.edit.trialUnitHour')" value="hour" />
                    </t-select>
                  </t-form-item>
                  <t-form-item :label="$t('products.edit.trialMaxPerUser')" name="trial_max_per_user">
                    <t-input-number v-model="form.trial_max_per_user" :min="-1" :max="1000" style="width: 100%" />
                    <span class="product-edit-field-hint">{{ $t('products.edit.trialMaxPerUserHint') }}</span>
                  </t-form-item>
                  <t-form-item :label="$t('products.edit.trialNumRule')" name="trial_num_rule">
                    <t-switch v-model="form.trial_num_rule" :custom-value="[1, 0]" />
                    <span class="product-edit-field-hint">{{ $t('products.edit.trialNumRuleHint') }}</span>
                  </t-form-item>
                  <t-form-item :label="$t('products.edit.trialConditions')" name="trial_conditions">
                    <t-checkbox-group v-model="form.trial_conditions" class="product-edit-trial-conditions">
                      <t-checkbox value="realname" :label="$t('products.edit.trialConditionRealname')" />
                      <t-checkbox value="phone" :label="$t('products.edit.trialConditionPhone')" />
                      <t-checkbox value="email" :label="$t('products.edit.trialConditionEmail')" />
                      <t-checkbox value="wechat" :label="$t('products.edit.trialConditionWechat')" />
                    </t-checkbox-group>
                  </t-form-item>
                </div>
              </div>

              <!-- 付款类型（对齐魔方 pay_type）：决定购买页的周期按钮形态 -->
              <div class="product-edit-constraints-block">
                <div class="product-edit-trial-head">
                  <strong>{{ $t('products.edit.payTypeTitle') }}</strong>
                </div>
                <p class="product-edit-trial-hint">{{ $t('products.edit.payTypeHint') }}</p>
                <t-form-item :label="$t('products.edit.payTypeLabel')" name="pay_type">
                  <t-select v-model="form.pay_type">
                    <t-option :label="$t('products.edit.payTypeRecurring')" value="recurring" />
                    <t-option :label="$t('products.edit.payTypeFree')" value="free" />
                    <t-option :label="$t('products.edit.payTypeOnetime')" value="onetime" />
                  </t-select>
                </t-form-item>
                <t-form-item :label="$t('products.edit.referralRateLabel')" name="referral_reward_rate">
                  <t-input-number
                    v-model="form.referral_reward_rate"
                    :min="0"
                    :max="100"
                    :decimal-places="2"
                    :placeholder="$t('products.edit.referralRatePlaceholder')"
                    style="width: 100%"
                  />
                  <span class="product-edit-field-hint">{{ $t('products.edit.referralRateHint') }}</span>
                </t-form-item>
                <p v-if="form.pay_type === 'free'" class="product-edit-trial-hint">
                  {{ $t('products.edit.payTypeFreeHint') }}
                </p>
                <p v-else-if="form.pay_type === 'onetime'" class="product-edit-trial-hint">
                  {{ $t('products.edit.payTypeOnetimeHint') }}
                </p>
              </div>

              <!-- 购买约束：单账户限购 / 开通密码规则 / 主机名允许字符（对齐魔方商品编辑） -->
              <div class="product-edit-constraints-block">
                <div class="product-edit-trial-head">
                  <strong>{{ $t('products.edit.purchaseConstraintsTitle') }}</strong>
                </div>
                <p class="product-edit-trial-hint">{{ $t('products.edit.purchaseConstraintsHint') }}</p>
                <div class="product-edit-grid">
                  <t-form-item :label="$t('products.edit.maxPerUser')" name="max_per_user">
                    <t-input-number v-model="form.max_per_user" :min="0" :max="10000" style="width: 100%" />
                    <span class="product-edit-field-hint">{{ $t('products.edit.maxPerUserHint') }}</span>
                  </t-form-item>
                  <t-form-item
                    v-if="form.max_per_user > 0"
                    :label="$t('products.edit.maxPerUserRule')"
                    name="max_per_user_rule"
                  >
                    <t-select v-model="form.max_per_user_rule">
                      <t-option :label="$t('products.edit.maxPerUserRuleActive')" value="active" />
                      <t-option :label="$t('products.edit.maxPerUserRuleAny')" value="any" />
                    </t-select>
                  </t-form-item>
                </div>

                <div class="product-edit-trial-head">
                  <strong>{{ $t('products.edit.passwordRuleTitle') }}</strong>
                  <t-switch v-model="form.password_rule_enabled" :custom-value="[1, 0]" />
                </div>
                <p class="product-edit-trial-hint">{{ $t('products.edit.passwordRuleHint') }}</p>
                <div v-if="form.password_rule_enabled" class="product-edit-grid">
                  <t-form-item :label="$t('products.edit.passwordRuleLength')" name="password_rule_length">
                    <t-input-number v-model="form.password_rule_length" :min="6" :max="20" style="width: 100%" />
                  </t-form-item>
                  <t-form-item :label="$t('products.edit.passwordRuleCharsets')" name="password_rule_charsets">
                    <t-checkbox-group v-model="form.password_rule_charsets">
                      <t-checkbox value="uppercase" :label="$t('products.edit.charsetUppercase')" />
                      <t-checkbox value="lowercase" :label="$t('products.edit.charsetLowercase')" />
                      <t-checkbox value="digits" :label="$t('products.edit.charsetDigits')" />
                      <t-checkbox value="special" :label="$t('products.edit.charsetSpecial')" />
                    </t-checkbox-group>
                  </t-form-item>
                </div>

                <div class="product-edit-trial-head">
                  <strong>{{ $t('products.edit.hostnameCharsetTitle') }}</strong>
                </div>
                <p class="product-edit-trial-hint">{{ $t('products.edit.hostnameCharsetHint') }}</p>
                <t-form-item :label="$t('products.edit.passwordRuleCharsets')" name="hostname_charsets">
                  <t-checkbox-group v-model="form.hostname_charsets">
                    <t-checkbox value="uppercase" :label="$t('products.edit.charsetUppercase')" />
                    <t-checkbox value="lowercase" :label="$t('products.edit.charsetLowercase')" />
                    <t-checkbox value="digits" :label="$t('products.edit.charsetDigits')" />
                  </t-checkbox-group>
                </t-form-item>
              </div>
            </section>

            <!-- 定价 -->
            <section v-show="activeSection === 'pricing'" class="product-edit-section">
              <div class="product-edit-section-head">
                <h3 class="product-edit-section-title">{{ $t('products.catalog.sectionPricing') }}</h3>
                <div class="product-edit-section-actions">
                  <t-select v-model="pricingPlan" size="small" style="width: 150px" @change="syncPricingCycles">
                    <t-option
                      v-for="item in pricingPlanOptions"
                      :key="item.value"
                      :label="item.label"
                      :value="item.value"
                    />
                  </t-select>
                  <!-- 一次性动作：以月付价 × 周期月数写进勾选的周期，不监听月价变化 -->
                  <t-button size="small" variant="outline" @click="openPricingSync">
                    {{ $t('products.pricingSync.entry') }}
                  </t-button>
                </div>
              </div>

              <!-- 结果按「覆盖 / 跳过」分列，跳过必须说明原因，不许静默丢弃 -->
              <t-alert
                v-if="pricingSyncResult"
                class="product-edit-pricing-sync-result"
                :theme="pricingSyncResult.updated.length ? 'success' : 'warning'"
                close
                @close="pricingSyncResult = null"
              >
                <template #message>
                  <div class="product-edit-pricing-sync-result__title">
                    {{
                      $t('products.pricingSync.resultTitle', {
                        updated: pricingSyncResult.updated.length,
                        skipped: pricingSyncResult.skipped.length,
                      })
                    }}
                  </div>
                  <ul v-if="pricingSyncResult.updated.length" class="product-edit-pricing-sync-result__list">
                    <li v-for="row in pricingSyncResult.updated" :key="`updated-${row.cycle}`">
                      {{
                        $t('products.pricingSync.resultUpdatedLine', {
                          label: row.label,
                          before: row.before,
                          after: row.after,
                        })
                      }}
                    </li>
                  </ul>
                  <ul v-if="pricingSyncResult.skipped.length" class="product-edit-pricing-sync-result__list">
                    <li v-for="row in pricingSyncResult.skipped" :key="`skipped-${row.cycle}`">
                      {{
                        $t('products.pricingSync.resultSkippedLine', {
                          label: row.label,
                          current: row.current,
                        })
                      }}
                    </li>
                  </ul>
                </template>
              </t-alert>

              <div class="product-edit-grid">
                <t-form-item :label="$t('products.catalog.monthlyPrice')" name="monthly_price">
                  <t-input-number v-model="form.monthly_price" :min="0" style="width: 100%" />
                </t-form-item>
                <t-form-item :label="$t('products.catalog.quarterlyPrice')" name="quarterly_price">
                  <t-input-number v-model="form.quarterly_price" :min="0" style="width: 100%" />
                </t-form-item>
                <t-form-item :label="$t('products.catalog.semiannualPrice')" name="semiannually_price">
                  <t-input-number v-model="form.semiannually_price" :min="0" style="width: 100%" />
                </t-form-item>
                <t-form-item :label="$t('products.catalog.annualPrice')" name="annually_price">
                  <t-input-number v-model="form.annually_price" :min="0" style="width: 100%" />
                </t-form-item>
                <t-form-item :label="$t('products.edit.setupFee')" name="setup_fee">
                  <t-input-number v-model="form.setup_fee" :min="0" style="width: 100%" />
                  <span class="product-edit-field-hint">{{ $t('products.edit.setupFeeHint') }}</span>
                </t-form-item>
              </div>

              <!-- 每周期独立初装费（对齐魔方定价表「每周期两个数：初装费 + 价格」）：
                   留空的周期回落上方全局初装费 -->
              <div class="product-edit-constraints-block">
                <div class="product-edit-trial-head">
                  <strong>{{ $t('products.edit.setupFeesTitle') }}</strong>
                </div>
                <p class="product-edit-trial-hint">{{ $t('products.edit.setupFeesHint') }}</p>
                <div class="product-edit-grid">
                  <t-form-item :label="$t('products.catalog.monthlyPrice')" name="setup_fees.monthly">
                    <t-input-number
                      v-model="form.setup_fees.monthly"
                      :min="0"
                      style="width: 100%"
                      :placeholder="$t('products.edit.setupFeeInherit')"
                    />
                  </t-form-item>
                  <t-form-item :label="$t('products.catalog.quarterlyPrice')" name="setup_fees.quarterly">
                    <t-input-number
                      v-model="form.setup_fees.quarterly"
                      :min="0"
                      style="width: 100%"
                      :placeholder="$t('products.edit.setupFeeInherit')"
                    />
                  </t-form-item>
                  <t-form-item :label="$t('products.catalog.semiannualPrice')" name="setup_fees.semiannually">
                    <t-input-number
                      v-model="form.setup_fees.semiannually"
                      :min="0"
                      style="width: 100%"
                      :placeholder="$t('products.edit.setupFeeInherit')"
                    />
                  </t-form-item>
                  <t-form-item :label="$t('products.catalog.annualPrice')" name="setup_fees.annually">
                    <t-input-number
                      v-model="form.setup_fees.annually"
                      :min="0"
                      style="width: 100%"
                      :placeholder="$t('products.edit.setupFeeInherit')"
                    />
                  </t-form-item>
                </div>
              </div>
            </section>

            <!-- 接口设置 -->
            <section v-show="activeSection === 'interface'" class="product-edit-section">
              <h3 class="product-edit-section-title">{{ $t('products.catalog.sectionAutoSetup') }}</h3>
              <div class="product-edit-tip">{{ $t('products.catalog.interfaceTip') }}</div>
              <div class="product-edit-interface-panel">
                <t-form-item :label="$t('products.catalog.provider')" name="supplier_id">
                  <t-select
                    v-model="form.supplier_id"
                    filterable
                    clearable
                    :placeholder="$t('products.catalog.selectProviderPlaceholder')"
                    :loading="supplierLoading"
                    @change="handleSupplierChange"
                  >
                    <t-option
                      v-for="item in supplierOptions"
                      :key="item.id"
                      :label="supplierOptionLabel(item)"
                      :value="item.id"
                    >
                      <div class="product-edit-supplier-option">
                        <span>{{ item.name || item.id }}</span>
                        <span>{{ supplierInterfaceTypeLabel(item) }}</span>
                      </div>
                    </t-option>
                  </t-select>
                </t-form-item>
                <t-form-item :label="$t('products.catalog.providerProduct')" name="upstream_product_id">
                  <div class="product-edit-supplier-product-row">
                    <t-cascader
                      v-model="form.upstream_product_id"
                      :options="supplierProductCascaderOptions"
                      filterable
                      clearable
                      :placeholder="$t('products.catalog.selectProviderProductPlaceholder')"
                      :loading="supplierProductLoading"
                      :disabled="!form.supplier_id"
                      value-mode="onlyLeaf"
                      :show-all-levels="false"
                      :popup-props="{ overlayClassName: 'product-edit-supplier-product-popup' }"
                    />
                    <t-button
                      theme="primary"
                      :loading="supplierProductLoading"
                      :disabled="!form.supplier_id"
                      @click="loadSupplierProducts(form.supplier_id, true)"
                    >
                      {{ $t('products.catalog.syncData') }}
                    </t-button>
                  </div>
                </t-form-item>
                <div class="product-edit-interface-grid">
                  <t-form-item :label="$t('products.catalog.autoSetup')" name="auto_setup">
                    <div class="product-edit-switch-line">
                      <span>{{ $t('products.catalog.manual') }}</span>
                      <t-switch v-model="form.auto_setup" :custom-value="[1, 0]" />
                      <span>{{ $t('products.catalog.automatic') }}</span>
                    </div>
                  </t-form-item>
                  <t-form-item :label="$t('products.edit.listingStatus')" name="interface_status">
                    <div class="product-edit-switch-line">
                      <span>{{ $t('products.edit.unlisted') }}</span>
                      <t-switch v-model="form.status" :custom-value="[1, 0]" />
                      <span>{{ $t('products.edit.listed') }}</span>
                    </div>
                  </t-form-item>
                </div>
              </div>
            </section>

            <!-- 产品配置 -->
            <section v-show="activeSection === 'config'" class="product-edit-section">
              <div class="product-edit-section-head">
                <h3 class="product-edit-section-title">{{ $t('products.catalog.sectionProductConfig') }}</h3>
                <div class="product-edit-section-actions">
                  <t-button size="small" variant="outline" :loading="configTemplateLoading" @click="pullConfigTemplate">
                    {{ $t('products.catalog.pullTemplate') }}
                  </t-button>
                  <t-button size="small" theme="primary" variant="outline" @click="openConfigOptionDialog()">{{
                    $t('products.catalog.addConfig')
                  }}</t-button>
                </div>
              </div>
              <div class="product-edit-config-panel">
                <div class="product-edit-config-count">
                  {{ form.config_options.length }}{{ $t('products.catalog.configCountSuffix') }}
                </div>
                <div v-if="form.config_options.length" class="product-edit-config-list">
                  <article v-for="(item, index) in form.config_options" :key="item.uid || item.field || index">
                    <div>
                      <strong>{{ item.name || item.option_name || item.field }}</strong>
                      <span>{{ item.field || '-' }} · {{ configOptionModeLabel(item) }}</span>
                    </div>
                    <t-space size="small">
                      <t-button
                        size="small"
                        variant="text"
                        theme="primary"
                        @click="openConfigOptionDialog(item, index)"
                        >{{ $t('products.catalog.edit') }}</t-button
                      >
                      <t-button size="small" variant="text" theme="danger" @click="removeConfigOption(index)">{{
                        $t('products.catalog.delete')
                      }}</t-button>
                    </t-space>
                  </article>
                </div>
                <t-empty v-else :description="$t('products.catalog.emptyConfigOption')" />
              </div>
            </section>

            <!-- 商品描述 -->
            <section v-show="activeSection === 'description'" class="product-edit-section">
              <div class="product-edit-section-head">
                <h3 class="product-edit-section-title">{{ t('products.description.sectionTitle') }}</h3>
                <div class="product-edit-section-actions">
                  <t-switch
                    v-model="descriptionAutoSync"
                    :custom-value="[1, 0]"
                    :disabled="!isEdit"
                    :label="[$t('products.description.autoSyncEnabled'), $t('products.description.autoSyncOffLabel')]"
                    @change="handleDescriptionAutoSyncChange"
                  />
                  <t-button
                    size="small"
                    variant="outline"
                    :loading="descriptionSyncing"
                    :disabled="!isEdit"
                    @click="syncDescriptionFromUpstream"
                  >
                    {{ $t('products.description.syncFromUpstream') }}
                  </t-button>
                </div>
              </div>
              <p class="product-edit-section-hint">{{ $t('products.description.autoSyncHint') }}</p>
              <t-loading :loading="descriptionLoading" size="small">
                <product-description-editor
                  v-model="form.description"
                  :auto-html="descriptionAutoHtml"
                  :auto-items="descriptionAutoItems"
                  :source="descriptionSource"
                />
              </t-loading>
            </section>
          </t-form>
        </div>
      </div>

      <div class="product-edit-footer">
        <t-button variant="outline" @click="goBack">{{ $t('products.catalog.cancel') }}</t-button>
        <t-button theme="primary" :loading="submitting" @click="submit">{{
          $t('products.catalog.saveChanges')
        }}</t-button>
      </div>
    </div>

    <!-- 配置项编辑弹窗 -->
    <t-dialog
      v-model:visible="configOptionDialogVisible"
      class="config-option-edit-dialog"
      :header="
        configOptionEditingIndex >= 0 ? $t('products.catalog.editConfigOption') : $t('products.catalog.addConfigOption')
      "
      width="760px"
      :confirm-btn="{ content: $t('products.catalog.saveConfig'), loading: configOptionSubmitting }"
      @confirm="submitConfigOption"
    >
      <t-form class="config-option-edit-form" :data="configOptionForm" label-align="top">
        <div class="config-option-basic-grid">
          <t-form-item :label="$t('products.catalog.configOptionName')" name="name" required-mark>
            <t-input
              v-model="configOptionForm.name"
              :placeholder="$t('products.catalog.configOptionNamePlaceholder')"
            />
          </t-form-item>
          <t-form-item :label="$t('products.catalog.configOptionType')" name="option_mode" required-mark>
            <t-select v-model="configOptionForm.option_mode" @change="handleConfigOptionModeChange">
              <t-option :label="$t('products.catalog.optionModeSelect')" value="select" />
              <t-option :label="$t('products.catalog.optionModeRange')" value="range" />
              <t-option :label="$t('products.catalog.optionModeText')" value="text" />
            </t-select>
          </t-form-item>
          <t-form-item :label="$t('products.catalog.advancedSettings')">
            <t-checkbox v-model="configOptionForm.advanced" />
          </t-form-item>
          <t-form-item :label="$t('products.catalog.configField')" name="field" required-mark>
            <t-input v-model="configOptionForm.field" :placeholder="$t('products.catalog.configFieldPlaceholder')" />
          </t-form-item>
          <t-form-item :label="$t('products.catalog.optionDescription')">
            <t-input
              v-model="configOptionForm.description"
              :placeholder="$t('products.catalog.optionDescriptionPlaceholder')"
            />
          </t-form-item>
          <t-form-item :label="$t('products.catalog.suffixText')">
            <t-input
              v-model="configOptionForm.suffix_text"
              :placeholder="$t('products.catalog.suffixTextPlaceholder')"
            />
          </t-form-item>
        </div>

        <!-- 文字提示：只展示购买须知，不计价也不提交上游 -->
        <t-form-item
          v-if="configOptionForm.option_mode === 'text'"
          :label="$t('products.catalog.tipContent')"
          name="text_content"
        >
          <t-textarea
            v-model="configOptionForm.text_content"
            :placeholder="$t('products.catalog.tipContentPlaceholder')"
          />
        </t-form-item>
        <t-alert
          v-if="configOptionForm.option_mode === 'text'"
          class="config-option-mode-tip"
          theme="info"
          :message="configOptionTextTip"
        />

        <!-- 数量范围：数据范围即滑块上下限，需明确回传字段 -->
        <div v-else-if="configOptionForm.option_mode === 'range'" class="config-range-panel">
          <div class="config-range-head">
            <strong>{{ $t('products.catalog.dataRange') }}</strong>
            <span class="config-range-hint">{{ $t('products.catalog.dataRangeHint') }}</span>
          </div>
          <div class="config-range-grid">
            <t-form-item :label="$t('products.catalog.minValue')">
              <t-input-number v-model="configOptionForm.qty_minimum" :min="0" />
            </t-form-item>
            <t-form-item :label="$t('products.catalog.maxValue')">
              <t-input-number v-model="configOptionForm.qty_maximum" :min="0" />
            </t-form-item>
            <t-form-item :label="$t('products.catalog.step')">
              <t-input-number v-model="configOptionForm.qty_step" :min="1" />
            </t-form-item>
            <t-form-item :label="$t('products.catalog.unit')">
              <t-input v-model="configOptionForm.unit" :placeholder="$t('products.catalog.unitPlaceholder')" />
            </t-form-item>
            <t-form-item :label="$t('products.catalog.defaultValue')">
              <t-input-number v-model="configOptionForm.default_value" :min="0" />
            </t-form-item>
            <t-form-item :label="$t('products.catalog.submitFieldName')">
              <t-input
                v-model="configOptionForm.submit_field"
                :placeholder="$t('products.catalog.submitFieldNamePlaceholder')"
              />
            </t-form-item>
          </div>
        </div>

        <div v-else class="config-subitem-table">
          <div class="config-subitem-head">
            <strong>{{ $t('products.catalog.subItemList') }}</strong>
            <t-button size="small" variant="outline" @click="addConfigSubItemRow">{{
              $t('products.catalog.addSubItem')
            }}</t-button>
          </div>
          <div class="config-subitem-grid config-subitem-grid--header">
            <span>{{ $t('products.catalog.subItemName') }}</span>
            <span>{{ $t('products.catalog.subItemParamValue') }}</span>
            <span>{{ $t('products.catalog.subItemMonthlyPrice') }}</span>
            <span>{{ $t('products.catalog.subItemSetupFee') }}</span>
            <span>{{ $t('products.catalog.subItemCoefficient') }}</span>
            <span>{{ $t('products.catalog.subItemSort') }}</span>
            <span>{{ $t('products.catalog.subItemOperation') }}</span>
          </div>
          <div v-for="(row, index) in configOptionSubItemRows" :key="row.uid" class="config-subitem-grid">
            <t-input v-model="row.name" :placeholder="$t('products.catalog.subItemNamePlaceholder')" />
            <t-input v-model="row.value" :placeholder="$t('products.catalog.subItemValuePlaceholder')" />
            <t-input v-model="row.monthly_price" placeholder="0.00" />
            <t-input v-model="row.setup_fee" placeholder="0.00" />
            <t-input v-model="row.coefficient" placeholder="1" />
            <t-input-number v-model="row.sort_order" :min="0" theme="column" />
            <t-button
              shape="square"
              variant="outline"
              :disabled="configOptionSubItemRows.length <= 1"
              @click="removeConfigSubItemRow(index)"
            >
              <delete-icon />
            </t-button>
          </div>
        </div>
        <div class="config-option-markup-panel">
          <div class="config-option-markup-head">
            <div>
              <strong>{{ $t('products.edit.markupTitle') }}</strong>
              <span class="config-option-markup-hint">
                {{ $t('products.edit.markupHint') }}
              </span>
            </div>
            <t-switch v-model="configOptionForm.markup_enabled" />
          </div>
          <div v-if="configOptionForm.markup_enabled" class="config-option-markup-body">
            <t-radio-group v-model="configOptionForm.markup_mode" variant="default-filled">
              <t-radio-button value="inherit">{{ $t('products.catalog.followUpstream') }}</t-radio-button>
              <t-radio-button value="multiplier">{{ $t('products.edit.markupMultiplier') }}</t-radio-button>
              <t-radio-button value="fixed">{{ $t('products.edit.markupFixed') }}</t-radio-button>
              <t-radio-button value="both">{{ $t('products.edit.markupBoth') }}</t-radio-button>
            </t-radio-group>

            <div class="config-option-markup-tip">
              <template v-if="configOptionForm.markup_mode === 'inherit'">
                {{ $t('products.edit.markupInheritHint') }}
              </template>
              <template v-else-if="configOptionForm.markup_mode === 'multiplier'">
                {{ $t('products.edit.markupMultiplierHint') }}
              </template>
              <template v-else-if="configOptionForm.markup_mode === 'fixed'">
                {{ $t('products.edit.markupFixedHint') }}
              </template>
              <template v-else>{{ $t('products.edit.markupBothHint') }}</template>
            </div>

            <div class="config-option-markup-grid">
              <t-form-item
                v-if="configOptionForm.markup_mode === 'fixed' || configOptionForm.markup_mode === 'both'"
                :label="
                  configOptionForm.option_mode === 'range'
                    ? $t('products.edit.markupUnitPriceRange')
                    : $t('products.edit.markupUnitPrice')
                "
              >
                <t-input-number
                  v-model="configOptionForm.markup_unit_price"
                  :min="0"
                  :step="0.5"
                  :decimal-places="2"
                  theme="column"
                />
              </t-form-item>
              <t-form-item
                v-if="configOptionForm.markup_mode === 'multiplier' || configOptionForm.markup_mode === 'both'"
                :label="$t('products.edit.markupMultiplierLabel')"
              >
                <t-input-number
                  v-model="configOptionForm.markup_multiplier"
                  :min="0"
                  :step="0.1"
                  :decimal-places="2"
                  theme="column"
                />
              </t-form-item>
              <t-form-item
                v-if="configOptionForm.markup_mode === 'both'"
                :label="$t('products.edit.markupExtraAmount')"
              >
                <t-input-number
                  v-model="configOptionForm.markup_extra_amount"
                  :min="0"
                  :step="1"
                  :decimal-places="2"
                  theme="column"
                />
              </t-form-item>
            </div>
          </div>
        </div>
        <div class="config-option-footer-row">
          <t-form-item :label="$t('products.catalog.sortOrder')" name="sort_order">
            <t-input-number v-model="configOptionForm.sort_order" :min="0" />
          </t-form-item>
          <t-form-item :label="$t('products.catalog.switches')">
            <t-space>
              <t-checkbox v-model="configOptionForm.required">{{ $t('products.catalog.required') }}</t-checkbox>
              <t-checkbox v-model="configOptionForm.hidden">{{ $t('products.catalog.hidden') }}</t-checkbox>
              <t-checkbox v-model="configOptionForm.discount_exempt">
                {{ $t('products.catalog.discountExempt') }}
              </t-checkbox>
            </t-space>
          </t-form-item>
        </div>
        <!-- 配置项联动（对齐魔方商品编辑的「配置项联动」）：
             依赖字段取值落在允许列表内时本项才可选；两个输入都空 = 无联动 -->
        <div class="config-option-linkage-row">
          <t-form-item :label="$t('products.catalog.linkageField')" name="depends_on_field">
            <t-input
              v-model="configOptionForm.depends_on_field"
              :placeholder="$t('products.catalog.linkageFieldPlaceholder')"
            />
          </t-form-item>
          <t-form-item :label="$t('products.catalog.linkageValues')" name="depends_on_values_text">
            <t-input
              v-model="configOptionForm.depends_on_values_text"
              :placeholder="$t('products.catalog.linkageValuesPlaceholder')"
            />
          </t-form-item>
        </div>
        <p class="config-option-linkage-hint">{{ $t('products.catalog.linkageHint') }}</p>
      </t-form>
    </t-dialog>

    <!-- 按月价同步到其他周期：预览确认 → 服务端写库 → 结果按「覆盖 / 跳过」分列 -->
    <pricing-sync-dialog
      v-model:visible="pricingSyncVisible"
      :product-id="productId"
      :monthly-price="loadedMonthlyPrice"
      :current-prices="{
        quarterly: loadedPrices.quarterly,
        semiannually: loadedPrices.semiannually,
        annually: loadedPrices.annually,
      }"
      @synced="handlePricingSynced"
    />
  </div>
</template>
<script setup lang="ts">
import { ChevronLeftIcon, DeleteIcon } from 'tdesign-icons-vue-next';
import type { FormRules, SelectValue } from 'tdesign-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import { adminApi } from '@/api/admin';
import type {
  ProductCategoryRecord,
  ProductDescriptionItem,
  ProductPricingSyncResult,
  ProductRecord,
} from '@/api/product';
import { productApi } from '@/api/product';
import type { SupplierRecord } from '@/api/supplier';
import { supplierApi } from '@/api/supplier';
import { t } from '@/locales';
import { useListInvalidation } from '@/store';
import type { DescriptionSyncResult } from '@/utils/descriptionSyncResult';
import { describeDescriptionSyncResult } from '@/utils/descriptionSyncResult';

import PricingSyncDialog from './components/PricingSyncDialog.vue';
import ProductDescriptionEditor from './components/ProductDescriptionEditor.vue';
import {
  errorMessage,
  findProductGroupByKey,
  flattenCategories,
  productGroupLevel,
  productGroupOptionKey,
  productGroupPayload,
  providerTypeFallbackLabels,
  toPlainRecord,
} from './composables/useProductShared';

defineOptions({ name: 'AdminProductEdit' });

/**
 * 区间型（滑块/数量）配置项的 option_type 数值集合。
 *
 * 与后端 ProductConfigOptionPresenter::RANGE_OPTION_TYPES、
 * HandlesOrderCalculation::RANGE_TYPES、购买页 QTY_OPTION_TYPES 保持一致：
 * 三处都按 (int) 比对这个集合，写入时必须落在集合内才被识别为数量项。
 */
const RANGE_OPTION_TYPES = [4, 7, 9, 11, 14, 15, 16, 17, 18, 19];

// --- Router ---
const route = useRoute();
const router = useRouter();

const productId = computed(() => {
  const id = route.params.id;
  return id ? Number(id) : 0;
});
const isEdit = computed(() => productId.value > 0);

// --- Section nav ---
const activeSection = ref('basic');
const sections = [
  { key: 'basic', label: t('products.edit.sectionBasic'), description: t('products.edit.sectionBasicHint') },
  { key: 'pricing', label: t('products.catalog.sectionPricing'), description: t('products.edit.sectionPricingHint') },
  {
    key: 'interface',
    label: t('products.edit.sectionInterface'),
    description: t('products.edit.sectionInterfaceHint'),
  },
  {
    key: 'config',
    label: t('products.catalog.sectionProductConfig'),
    description: t('products.edit.sectionConfigHint'),
  },
  {
    key: 'description',
    label: t('products.description.sectionTitle'),
    description: t('products.description.sectionHint'),
  },
];

// --- Form ---
const listInvalidation = useListInvalidation();
const formRef = ref();
const submitting = ref(false);
const form = reactive({
  display_name: '',
  product_spec_display: '',
  selected_product_group_key: null as string | number | null,
  monthly_price: 0,
  quarterly_price: 0,
  semiannually_price: 0,
  annually_price: 0,
  auto_setup: 1,
  status: 1,
  supplier_id: '' as number | string,
  upstream_product_id: '' as number | string,
  console_template: 'compute' as ConsoleTemplate,
  config_options: [] as ConfigOptionRecord[],
  product_discount_group_id: null as number | null,
  description: '',
  stock: -1,
  allow_qty: 0,
  pay_type: 'recurring' as 'recurring' | 'free' | 'onetime' | 'day' | 'hour',
  // 商品级推介佣金率（百分比）：空 = 跟随会员等级/全局费率
  referral_reward_rate: '' as string | number,
  setup_fee: 0,
  // 每周期独立初装费（对齐魔方定价表）：未配置的周期回落全局 setup_fee
  setup_fees: { monthly: '', quarterly: '', semiannually: '', annually: '' } as Record<string, string | number>,
  sort_order: 0,
  trial_enabled: 0,
  trial_days: 7,
  trial_price: 0,
  trial_once_per_user: 1,
  trial_cycle_type: 'day' as 'day' | 'hour',
  trial_max_per_user: 1,
  trial_num_rule: 0,
  trial_conditions: [] as string[],
  // 购买约束（对齐魔方 clientscount / password_rule_* / host_rule_*）：
  // max_per_user=0 表示不限；密码规则与主机名字符集用「启用开关 + 字符类数组」。
  max_per_user: 0,
  max_per_user_rule: 'active' as 'active' | 'any',
  password_rule_enabled: 0,
  password_rule_length: 13,
  password_rule_charsets: ['uppercase', 'lowercase', 'digits'] as string[],
  hostname_charsets: ['digits'] as string[],
});

/**
 * 编辑页加载详情时快照的 purchase_requires（require_verification / require_phone /
 * provision_hostname 等不在表单里的旧键）。保存时原样带回，配合后端的
 * normalizePurchaseRequires 实现「未编辑的键不丢」。
 */
let loadedPurchaseRequires: Record<string, unknown> = {};

// --- Discount groups ---
const discountGroupLoading = ref(false);
const discountGroupOptions = ref<
  Array<{ id: number; name?: string; code?: string; min_discount_rate?: number | string }>
>([]);

async function loadDiscountGroups() {
  discountGroupLoading.value = true;
  try {
    const response = await adminApi.agentDiscount.productDiscountGroups.list();
    discountGroupOptions.value = (Array.isArray(response) ? response : []).map((item) => ({
      id: Number(item.id),
      name: String(item.name || ''),
      code: String(item.code || ''),
      min_discount_rate: item.min_discount_rate,
    }));
  } catch {
    discountGroupOptions.value = [];
  } finally {
    discountGroupLoading.value = false;
  }
}

const rules: FormRules<typeof form> = {
  display_name: [{ required: true, message: t('products.edit.nameRequired'), trigger: 'blur' }],
  selected_product_group_key: [{ required: true, message: t('products.edit.categoryRequired'), trigger: 'change' }],
};

// --- Categories ---
const categoryTree = ref<ProductCategoryRecord[]>([]);
const categoryOptions = ref<ProductCategoryRecord[]>([]);

/**
 * 级联选项统一带上 `层级:ID` 复合键。
 *
 * 一/二/三级分组是三张独立自增表，裸 id 必然出现跨级重号（例如二级 53 与三级 53）。
 * 级联组件以 value 作为节点唯一标识，重号会让父节点展不开子级；查找时按 id 命中的
 * 也可能是同号的上级节点，进而漏掉 third_product_group_id 让保存被后端拦下。
 */
const categoryCascaderOptions = computed(() => decorateCascaderKeys(categoryTree.value));

function decorateCascaderKeys(nodes: ProductCategoryRecord[]): ProductCategoryRecord[] {
  return nodes.map((node) => {
    const children = Array.isArray(node.children) ? decorateCascaderKeys(node.children) : [];
    // 商品只能挂在三级分组下（products.product_group_id 外键指向 third_product_groups）。
    // 级联是 onlyLeaf：一棵没有子级的二级分组会被当成叶子、放管理员选中，
    // 提交出去就是 third_product_group_id = null，后端必 422。
    // 这里把这类「不是三级又没有子级」的节点标成不可选，从入口上堵掉；
    // 光置灰不够，标签后半句直接告诉他下一步要做什么。
    const selectable = children.length > 0 || productGroupLevel(node) === 3;
    const baseLabel = String(node.label ?? node.name ?? '');

    return {
      ...node,
      label: selectable ? node.label : `${baseLabel}（${t('products.edit.groupNeedsThirdLevel')}）`,
      option_key: productGroupOptionKey(node),
      children,
      disabled: !selectable,
    };
  });
}

// --- Pricing ---
const pricingPlan = ref('standard');
const pricingPlanOptions = [
  {
    value: 'standard',
    label: t('products.edit.discountNone'),
    ratios: { quarterly: 3, semiannually: 6, annually: 12 },
  },
  {
    value: 'annual',
    label: t('products.edit.discountAnnual'),
    ratios: { quarterly: 3, semiannually: 6, annually: 10 },
  },
  {
    value: 'bulk',
    label: t('products.edit.discountBulk'),
    ratios: { quarterly: 2.7, semiannually: 5.1, annually: 8.4 },
  },
  { value: 'rule1', label: t('products.edit.discountRule1'), ratios: { quarterly: 3, semiannually: 4.8, annually: 9 } },
  {
    value: 'rule2',
    label: t('products.edit.discountRule2'),
    ratios: { quarterly: 2.7, semiannually: 5.1, annually: 9.6 },
  },
];

// --- Suppliers ---
const supplierOptions = ref<SupplierRecord[]>([]);
const supplierLoading = ref(false);
const supplierProductOptions = ref<SupplierBatchProduct[]>([]);
const supplierProductLoading = ref(false);

interface SupplierBatchProduct {
  id: number;
  name: string;
  type_label: string;
  remote_group_name: string;
  [key: string]: unknown;
}

const supplierProductCascaderOptions = computed(() => {
  const groups = new Map<string, SupplierBatchProduct[]>();
  supplierProductOptions.value.forEach((item) => {
    const groupName = String(item.remote_group_name || item.type_label || t('products.catalog.defaultGroup'));
    const list = groups.get(groupName) || [];
    list.push(item);
    groups.set(groupName, list);
  });
  return Array.from(groups.entries()).map(([groupName, items], index) => ({
    label: groupName,
    value: `supplier-product-group-${index}`,
    children: items.map((item) => ({
      label: supplierProductOptionLabel(item),
      value: item.id,
    })),
  }));
});

// --- Config options ---
interface ConfigOptionRecord {
  uid?: string;
  field: string;
  name: string;
  option_name?: string;
  option_mode: string;
  parameter?: string;
  sub?: Array<Record<string, unknown>>;
  sub_items?: Array<Record<string, unknown>>;
  markup?: ConfigOptionMarkup | null;
  required?: boolean;
  hidden?: boolean;
  sort_order?: number;
  [key: string]: unknown;
}

/** 加价方式：inherit 跟随上游价 / multiplier 上游价×倍率 / fixed 商家自定义单价 / both 组合 */
type MarkupMode = 'inherit' | 'multiplier' | 'fixed' | 'both';

interface ConfigOptionMarkup {
  enabled: boolean;
  mode: MarkupMode;
  multiplier: number;
  unit_price: number;
  extra_amount: number;
}

type ConsoleTemplate = 'compute' | 'port_mapping' | 'cdn' | 'virtualhost';

/** 配置项在后台可编辑的呈现类型 */
type ConfigOptionEditMode = 'select' | 'range' | 'text';

interface ConfigOptionSubItemFormRow {
  uid: string;
  name: string;
  value: string;
  monthly_price: string;
  // 子项初装费（对齐魔方子项 setup_fee）：一次性费用，汇总进设置费
  setup_fee: string;
  // 子项系数（对齐魔方子项 coefficient）：作用于子项周期价，默认 1
  coefficient: string;
  sort_order: number;
}

const configOptionDialogVisible = ref(false);
const configOptionSubmitting = ref(false);
const configOptionEditingIndex = ref(-1);
const configTemplateLoading = ref(false);
const configOptionForm = reactive({
  name: '',
  field: '',
  option_mode: 'select',
  parameter: '',
  sub_items_text: '',
  description: '',
  suffix_text: '',
  // 数量范围（滑块）字段
  qty_minimum: 0,
  qty_maximum: 0,
  qty_step: 1,
  unit: '',
  default_value: 0,
  submit_field: '',
  // 文字提示（仅展示）字段
  text_content: '',
  advanced: true,
  required: true,
  hidden: false,
  // 配置项级 is_discount（对齐魔方）：true = 该项金额不参与折扣
  discount_exempt: false,
  // 配置项联动（对齐魔方）：依赖字段 + 允许值（逗号分隔）
  depends_on_field: '',
  depends_on_values_text: '',
  sort_order: 0,
  // 加价设置：默认 inherit（跟随上游价），与后端 resolveConfigOptionMarkup 口径一致
  markup_enabled: false,
  markup_mode: 'inherit' as MarkupMode,
  markup_multiplier: 1,
  markup_unit_price: 0,
  markup_extra_amount: 0,
});
const configOptionSubItemRows = ref<ConfigOptionSubItemFormRow[]>([]);

/** 文字提示类型的固定说明：避免管理员把它当真实规格配置使用 */
const configOptionTextTip = computed(() => {
  const field = configOptionForm.field.trim();
  return field
    ? t('products.catalog.optionDescriptionHintExcluded', { field })
    : t('products.catalog.optionDescriptionHint');
});

// --- Lifecycle ---
onMounted(async () => {
  await Promise.all([loadCategories(), loadSuppliers(), loadDiscountGroups()]);
  if (isEdit.value) {
    await loadProductDetail();
  }
  await loadProductDescription();
});

// --- Data loading ---
async function loadCategories() {
  try {
    const response = await productApi.categories();
    const tree = response.tree;
    categoryTree.value = tree;
    categoryOptions.value = flattenCategories(tree);
  } catch {
    // ignore
  }
}

async function loadSuppliers() {
  supplierLoading.value = true;
  try {
    const response = await supplierApi.list({ status: 1, page: 1, page_size: 100 });
    supplierOptions.value = Array.isArray(response.list) ? response.list : [];
  } catch {
    supplierOptions.value = [];
  } finally {
    supplierLoading.value = false;
  }
}

async function loadProductDetail() {
  try {
    const detail = await productApi.detail(productId.value);
    const upstreamBinding = toPlainRecord(detail.upstream_binding);
    Object.assign(form, {
      display_name: resolveDisplayName(detail),
      product_spec_display: detail.product_spec_display || detail.cpu_memory_display || '',
      selected_product_group_key: productGroupOptionKey(detail) || null,
      monthly_price: pricingValue(detail, 'monthly', detail.monthly_price),
      quarterly_price: pricingValue(detail, 'quarterly'),
      semiannually_price: pricingValue(detail, 'semiannually'),
      annually_price: pricingValue(detail, 'annually'),
      auto_setup: Number(detail.auto_setup ?? 1),
      status: Number(detail.status ?? 1),
      supplier_id: upstreamBinding.supplier_id || '',
      upstream_product_id: Number(upstreamBinding.upstream_product_id) || upstreamBinding.upstream_product_id || '',
      console_template: normalizeConsoleTemplate(detail.console_template),
      config_options: normalizeConfigOptions(detail.config_options),
      product_discount_group_id: resolveDiscountGroupId(detail),
      description: String(detail.description ?? ''),
      // 库存 / 设置费 / 排序 / 试用：这几项在详情里可能缺省，
      // 缺省时沿用「不限库存 / 0 设置费 / 排序 0 / 不试用」的既有语义
      stock: Number(detail.stock ?? -1),
      // 归一层把 provisioning 平铺到顶层（stock/auto_setup/allow_qty 都是平铺键）
      allow_qty: Number((detail.allow_qty ?? toPlainRecord(detail.provisioning).allow_qty) ? 1 : 0),
      // 商品级推介佣金率：null/未配置 = 跟随会员等级（输入框留空）
      referral_reward_rate:
        detail.referral_reward_rate === null || detail.referral_reward_rate === undefined
          ? ''
          : Number(detail.referral_reward_rate),
      pay_type: (['recurring', 'free', 'onetime', 'day', 'hour'] as const).includes(
        String(detail.pay_type) as 'recurring',
      )
        ? (String(detail.pay_type) as 'recurring')
        : 'recurring',
      setup_fee: Number(detail.setup_fee ?? 0),
      setup_fees: {
        monthly: String(toPlainRecord(detail.setup_fees).monthly ?? ''),
        quarterly: String(toPlainRecord(detail.setup_fees).quarterly ?? ''),
        semiannually: String(toPlainRecord(detail.setup_fees).semiannually ?? ''),
        annually: String(toPlainRecord(detail.setup_fees).annually ?? ''),
      },
      sort_order: Number(detail.sort_order ?? 0),
      trial_enabled: Number(toPlainRecord(detail.trial).enabled ? 1 : 0),
      trial_days: Number(toPlainRecord(detail.trial).days ?? 7) || 7,
      trial_price: Number(toPlainRecord(detail.trial).price ?? 0),
      trial_once_per_user: Number(toPlainRecord(detail.trial).once_per_user === false ? 0 : 1),
      trial_cycle_type: String(toPlainRecord(detail.trial).cycle_type || 'day') === 'hour' ? 'hour' : 'day',
      trial_max_per_user: Number(toPlainRecord(detail.trial).max_per_user ?? 1),
      trial_num_rule: Number(toPlainRecord(detail.trial).num_rule ? 1 : 0),
      trial_conditions: Array.isArray(toPlainRecord(detail.trial).conditions)
        ? (toPlainRecord(detail.trial).conditions as string[])
        : [],
    });
    // 购买约束：require_verification / require_phone / provision_hostname 这几个
    // 旧键不进表单，但保存时要原样带回（后端对 purchase_requires 是整体覆盖，
    // 丢了就会把已有约束清掉），先存快照。
    loadedPurchaseRequires = toPlainRecord(detail.purchase_requires ?? detail.purchase_requirements);
    const passwordRule = toPlainRecord(loadedPurchaseRequires.provision_credential_rule);
    const hostnameCharset = toPlainRecord(loadedPurchaseRequires.provision_hostname_charset);
    Object.assign(form, {
      max_per_user: Number(loadedPurchaseRequires.max_per_user ?? 0),
      max_per_user_rule: String(loadedPurchaseRequires.max_per_user_rule || 'active') === 'any' ? 'any' : 'active',
      password_rule_enabled: Object.keys(passwordRule).length > 0 ? 1 : 0,
      password_rule_length: Number(passwordRule.length ?? 13) || 13,
      // 商品从未配置过规则时保留表单默认字符集（大写+小写+数字 / 数字），
      // 否则第一次打开开关就会因「至少选一」被拦，保存不出去。
      password_rule_charsets: (() => {
        const saved = (['uppercase', 'lowercase', 'digits', 'special'] as const).filter((key) =>
          Boolean(passwordRule[key]),
        );

        return saved.length > 0 ? saved : (['uppercase', 'lowercase', 'digits'] as string[]);
      })(),
      hostname_charsets: (() => {
        const saved = (['uppercase', 'lowercase', 'digits'] as const).filter((key) => Boolean(hostnameCharset[key]));

        return saved.length > 0 ? saved : (['digits'] as string[]);
      })(),
    });
    // 记住库里的价格：同步到其他周期只按这份价格换算，表单里的未保存改动要先保存
    snapshotLoadedPricing();
    if (form.supplier_id) {
      loadSupplierProducts(form.supplier_id);
    }
  } catch {
    MessagePlugin.error(t('products.edit.loadFailed'));
  }
}

// --- Description ---
const descriptionLoading = ref(false);
const descriptionAutoHtml = ref('');
const descriptionAutoItems = ref<ProductDescriptionItem[]>([]);
const descriptionSource = ref('empty');
// 描述自动同步是独立的执行开关：不随商品表单提交，改动即调用专用接口
const descriptionAutoSync = ref(0);
const descriptionSyncing = ref(false);

/**
 * 商品描述本身随商品表单一起提交，这里只额外拉一份只读数据：
 * 自动生成的 HTML 与来源，供编辑器提示与预览使用。
 */
async function loadProductDescription() {
  if (!isEdit.value) return;
  descriptionLoading.value = true;
  try {
    const detail = await productApi.description(productId.value);
    descriptionAutoHtml.value = String(detail.auto_html || '');
    descriptionAutoItems.value = Array.isArray(detail.auto_items) ? detail.auto_items : [];
    descriptionSource.value = String(detail.source || 'empty');
    descriptionAutoSync.value = Number(detail.description_sync_enabled || 0);
  } catch {
    descriptionAutoHtml.value = '';
    descriptionAutoItems.value = [];
    descriptionSource.value = 'empty';
  } finally {
    descriptionLoading.value = false;
  }
}

/** 从上游拉一次描述回填：上游内容可能与本地人工描述不同，同步后重新拉只读数据 */
async function syncDescriptionFromUpstream() {
  if (!isEdit.value) return;
  descriptionSyncing.value = true;
  try {
    const result = (await productApi.syncDescription(productId.value)) as DescriptionSyncResult;
    // 同步写的是 products.description（表单里的 form.description 就是它），
    // 只重拉 loadProductDescription()（自动生成预览）不会更新编辑器里那份原文，
    // 于是表现为「点了同步没反应，刷新才看到」。这里必须连商品详情一起重拉。
    await Promise.all([loadProductDetail(), loadProductDescription()]);
    // 提示必须反映真实结果：「上游没有描述」「目录里找不到商品」「与上游一致」
    // 曾经都只弹一句「上游描述已同步」，管理员因此以为同步坏了。
    const notice = describeDescriptionSyncResult(result);
    if (notice.tone === 'error') {
      MessagePlugin.error(notice.message);
    } else if (notice.tone === 'warning') {
      MessagePlugin.warning(notice.message);
    } else {
      MessagePlugin.success(notice.message);
    }
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('products.description.syncFailed')));
  } finally {
    descriptionSyncing.value = false;
  }
}

/** 自动同步开关：改动即保存；失败时回读一次，避免界面显示与库里不一致 */
async function handleDescriptionAutoSyncChange(value: unknown) {
  const enabled = Number(value) === 1 ? 1 : 0;
  try {
    await productApi.updateDescriptionAutoSync({
      product_ids: [Number(productId.value)],
      enabled,
    });
    MessagePlugin.success(
      enabled ? t('products.description.autoSyncOpened') : t('products.description.autoSyncClosed'),
    );
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('products.description.autoSyncFailed')));
    await loadProductDescription();
  }
}

// --- Supplier helpers ---
function supplierOptionLabel(row: SupplierRecord) {
  const typeLabel = supplierInterfaceTypeLabel(row);
  return typeLabel ? `${row.name || row.id} / ${typeLabel}` : String(row.name || row.id || '-');
}

function supplierInterfaceTypeLabel(row: SupplierRecord) {
  const upstreamBinding = toPlainRecord(row.upstream_binding);
  const rawType = String(upstreamBinding.provider_key || row.provider_key || '').trim();
  if (rawType && providerTypeFallbackLabels[rawType]) return providerTypeFallbackLabels[rawType];
  return row.provider_label || '';
}

function supplierProductOptionLabel(row: SupplierBatchProduct) {
  const typeLabel = row.type_label || row.remote_group_name || '';
  const productLabel = `#${row.id} · ${row.name || '-'}`;
  return typeLabel ? `${productLabel} · ${typeLabel}` : productLabel;
}

function handleSupplierChange(value: SelectValue) {
  const supplierId = typeof value === 'string' || typeof value === 'number' ? value : '';
  form.supplier_id = supplierId;
  form.upstream_product_id = '';
  supplierProductOptions.value = [];
  if (supplierId) {
    loadSupplierProducts(supplierId, true);
  }
}

async function loadSupplierProducts(supplierId: string | number, notify = false) {
  if (!supplierId) return;
  supplierProductLoading.value = true;
  try {
    const response = await supplierApi.products(supplierId, { silent: true });
    supplierProductOptions.value = buildSupplierBatchProducts(response);
    // 如果已绑定的上游商品不在同步列表中，补一个占位条目确保 cascader 能展示
    if (form.upstream_product_id) {
      const hasCurrent = supplierProductOptions.value.some(
        (item) => String(item.id) === String(form.upstream_product_id),
      );
      if (!hasCurrent) {
        supplierProductOptions.value.unshift({
          id: Number(form.upstream_product_id),
          name: t('products.catalog.boundProduct', { id: form.upstream_product_id }),
          type_label: t('products.catalog.currentBinding'),
          remote_group_name: '',
        });
      }
    }
  } catch (error) {
    if (notify) MessagePlugin.error(errorMessage(error, t('products.catalog.syncUpstreamFailed')));
  } finally {
    supplierProductLoading.value = false;
  }
}

function buildSupplierBatchProducts(response: unknown): SupplierBatchProduct[] {
  const raw = toPlainRecord(response);
  const list = Array.isArray(raw.products)
    ? raw.products
    : Array.isArray(raw.list)
      ? raw.list
      : Array.isArray(response)
        ? response
        : [];
  return list
    .map((item: Record<string, unknown>) => ({
      id: Number(item.id || item.product_id || 0),
      name: String(item.name || item.product_name || item.display_name || '-'),
      type_label: String(item.type_label || item.type_name || item.type || item.billingcycle || ''),
      remote_group_name: String(item.remote_group_name || item.group_name || item.second_group_name || ''),
    }))
    .filter((item) => item.id > 0);
}

// --- Pricing helpers ---
function pricingValue(source: Record<string, unknown> | null, cycle: string, fallback?: unknown) {
  if (!source) return fallback ?? 0;
  const pricing = toPlainRecord(source.pricing);
  const value = pricing[cycle] ?? fallback;
  if (value === null || value === undefined || value === '') return 0;
  return Number(value) || 0;
}

function syncPricingCycles() {
  const plan = pricingPlanOptions.find((item) => item.value === pricingPlan.value) || pricingPlanOptions[0];
  const monthly = Number(form.monthly_price || 0);
  if (monthly <= 0) {
    MessagePlugin.warning(t('products.edit.monthlyPriceRequired'));
    return;
  }
  form.quarterly_price = roundPrice(monthly * plan.ratios.quarterly);
  form.semiannually_price = roundPrice(monthly * plan.ratios.semiannually);
  form.annually_price = roundPrice(monthly * plan.ratios.annually);
  MessagePlugin.success(t('products.edit.cyclesSynced'));
}

function roundPrice(value: number) {
  return Number(value.toFixed(2));
}

function hasPositivePrice() {
  return [form.monthly_price, form.quarterly_price, form.semiannually_price, form.annually_price].some(
    (value) => Number(value || 0) > 0,
  );
}

/* ===== 按月价同步到其他周期（Issue #77） ===== */

const pricingSyncVisible = ref(false);
const pricingSyncResult = ref<ProductPricingSyncResult | null>(null);

/**
 * 加载时（以及每次同步成功后）的**库里**价格。
 *
 * 同步接口在服务端按库里的月付价换算，所以表单里存在未保存的定价改动时必须先拦住，
 * 否则管理员看到的是「按我写的价同步」，实际落库的却是旧价。
 */
const loadedMonthlyPrice = ref(0);
const loadedPrices = reactive({
  quarterly: 0,
  semiannually: 0,
  annually: 0,
});

function snapshotLoadedPricing() {
  loadedMonthlyPrice.value = Number(form.monthly_price || 0);
  loadedPrices.quarterly = Number(form.quarterly_price || 0);
  loadedPrices.semiannually = Number(form.semiannually_price || 0);
  loadedPrices.annually = Number(form.annually_price || 0);
}

function hasUnsavedPricing() {
  return (
    Number(form.monthly_price || 0) !== loadedMonthlyPrice.value ||
    Number(form.quarterly_price || 0) !== loadedPrices.quarterly ||
    Number(form.semiannually_price || 0) !== loadedPrices.semiannually ||
    Number(form.annually_price || 0) !== loadedPrices.annually
  );
}

function openPricingSync() {
  if (!isEdit.value) {
    MessagePlugin.warning(t('products.pricingSync.needSavedProduct'));

    return;
  }

  if (!(Number(form.monthly_price || 0) > 0)) {
    MessagePlugin.warning(t('products.pricingSync.monthlyRequired'));

    return;
  }

  // 服务端只认库里的价：先保存未落库的定价，避免「按 A 预览、按 B 落库」
  if (hasUnsavedPricing()) {
    MessagePlugin.warning(t('products.pricingSync.unsavedPricing'));

    return;
  }

  pricingSyncVisible.value = true;
}

function handlePricingSynced(result: ProductPricingSyncResult) {
  const pricing = (result.pricing || {}) as Record<string, unknown>;
  const readPrice = (cycle: string, current: number) => {
    const value = pricing[cycle];
    if (value === undefined || value === null || value === '') return current;

    const parsed = Number(value);

    return Number.isFinite(parsed) ? parsed : current;
  };

  form.monthly_price = readPrice('monthly', form.monthly_price);
  form.quarterly_price = readPrice('quarterly', form.quarterly_price);
  form.semiannually_price = readPrice('semiannually', form.semiannually_price);
  form.annually_price = readPrice('annually', form.annually_price);
  // 同步已经在服务端落库：把「库里现值」一起前移，别让下一次被误判成有未保存改动
  snapshotLoadedPricing();

  pricingSyncResult.value = result;

  if (result.updated.length) {
    MessagePlugin.success(t('products.pricingSync.resultUpdated', { count: result.updated.length }));
  }
  if (result.skipped.length) {
    MessagePlugin.warning(t('products.pricingSync.resultSkipped', { count: result.skipped.length }));
  }
}

// --- Config option helpers ---
function normalizeConsoleTemplate(value: unknown): ConsoleTemplate {
  const text = String(value ?? '')
    .trim()
    .toLowerCase();
  // cdn / virtualhost 必须原样保留：归一成 compute 会让这类商品打开控制台时
  // 走进通用计算控制台，前端专属的 CDN / 虚拟主机控制台分支永远不会命中，
  // 而且运营一保存就把库里的值覆盖回 compute。
  if (text === 'cdn' || text === 'port_mapping' || text === 'virtualhost') return text;
  return 'compute';
}

function normalizeConfigOptions(value: unknown): ConfigOptionRecord[] {
  const items = Array.isArray(value) ? value : [];
  return items.map((itemValue, index) => {
    const item = toPlainRecord(itemValue);
    const field = String(item.field || item.spec_key || `option_${index + 1}`).trim();
    const name = String(item.name || item.option_name || field).trim();
    return {
      ...item,
      uid: String(item.uid || `${field}-${index}`),
      field,
      name,
      option_name: name,
      option_mode: normalizeConfigOptionMode({ ...item, field, name } as ConfigOptionRecord),
      parameter: String(item.parameter || ''),
      sub: Array.isArray(item.sub) ? (item.sub as Array<Record<string, unknown>>) : [],
      sub_items: Array.isArray(item.sub_items)
        ? (item.sub_items as Array<Record<string, unknown>>)
        : Array.isArray(item.sub)
          ? (item.sub as Array<Record<string, unknown>>)
          : [],
      markup: item.markup ? normalizeMarkup(item.markup) : null,
      required: Boolean(item.required ?? true),
      hidden: Boolean(item.hidden ?? false),
      discount_exempt: Boolean(item.discount_exempt ?? false),
      // 配置项联动条件：结构不完整时置 null（无联动）
      depends_on: normalizeDependsOn(item.depends_on),
      sort_order: Number(item.sort_order || index + 1),
    };
  });
}

/**
 * 配置项联动条件归一（对齐魔方商品编辑的「配置项联动」）：
 * {field, values[]} 完整才返回对象，否则 null（无联动）。
 */
function normalizeDependsOn(raw: unknown): { field: string; values: string[] } | null {
  const record = toPlainRecord(raw);
  const field = String(record.field || '').trim();
  const values = Array.isArray(record.values)
    ? (record.values as unknown[]).map((value) => String(value).trim()).filter((value) => value !== '')
    : [];
  return field && values.length ? { field, values } : null;
}

/** 从弹窗两个输入组装联动条件；任一为空返回 null */
function buildDependsOnPayload(): { field: string; values: string[] } | null {
  const field = configOptionForm.depends_on_field.trim();
  const values = configOptionForm.depends_on_values_text
    .split(/[,，\s]+/)
    .map((value) => value.trim())
    .filter((value) => value !== '');
  return field && values.length ? { field, values } : null;
}

function serializeConfigOptions(options: ConfigOptionRecord[]) {
  return options.map((item, index) => {
    const markup = item.markup ? normalizeMarkup(item.markup) : null;
    const mode = normalizeConfigOptionMode(item);
    const base = {
      ...item,
      name: String(item.name || item.option_name || item.field || '').trim(),
      option_name: String(item.option_name || item.name || item.field || '').trim(),
      field: String(item.field || '').trim(),
      option_mode: mode,
      // 范围型与提示型字段必须原样回传：range 丢了 qty_maximum 会退化成
      // 0~9999 的滑块，text 丢了 text_content 购买页就没有提示文案。
      qty_minimum: mode === 'range' ? toNumber(item.qty_minimum) : 0,
      qty_maximum: mode === 'range' ? toNumber(item.qty_maximum) : 0,
      qty_step: mode === 'range' ? Math.max(1, toNumber(item.qty_step, 1)) : 1,
      unit: mode === 'range' ? String(item.unit || '').trim() : '',
      submit_field: String(item.submit_field || item.field || '').trim(),
      text_content: mode === 'text' ? String(item.text_content || '').trim() : '',
      parameter: String(item.parameter || '').trim(),
      required: mode === 'text' ? false : Boolean(item.required),
      hidden: Boolean(item.hidden),
      // 配置项级 is_discount（对齐魔方）：true = 该项金额不参与折扣
      discount_exempt: Boolean(item.discount_exempt),
      sort_order: Number(item.sort_order || index + 1),
    };
    // 未启用加价时不写入 markup 键，避免污染商品配置；提示项永不参与计价
    if (markup && markup.enabled && mode !== 'text') {
      return { ...base, markup };
    }
    const { markup: _omit, ...rest } = base as ConfigOptionRecord & { markup?: unknown };
    return rest;
  });
}

function normalizeMarkup(raw: unknown): ConfigOptionMarkup {
  const source = toPlainRecord(raw);
  const mode = String(source.mode || 'inherit') as MarkupMode;
  const validMode: MarkupMode[] = ['inherit', 'multiplier', 'fixed', 'both'];
  return {
    enabled: Boolean(source.enabled ?? false),
    mode: validMode.includes(mode) ? mode : 'inherit',
    multiplier: Number(source.multiplier ?? 1) || 1,
    unit_price: Number(source.unit_price ?? 0) || 0,
    extra_amount: Number(source.extra_amount ?? 0) || 0,
  };
}

function buildMarkupPayload(): ConfigOptionMarkup | null {
  // inherit 等同未启用，不写入 markup，保持数据库干净
  if (!configOptionForm.markup_enabled || configOptionForm.markup_mode === 'inherit') {
    return null;
  }
  return {
    enabled: true,
    mode: configOptionForm.markup_mode,
    multiplier: Number(configOptionForm.markup_multiplier) || 1,
    unit_price: Number(configOptionForm.markup_unit_price) || 0,
    extra_amount: Number(configOptionForm.markup_extra_amount) || 0,
  };
}

function resetConfigOptionForm() {
  Object.assign(configOptionForm, {
    name: '',
    field: '',
    option_mode: 'select',
    parameter: '',
    sub_items_text: '',
    description: '',
    suffix_text: '',
    qty_minimum: 0,
    qty_maximum: 0,
    qty_step: 1,
    unit: '',
    default_value: 0,
    submit_field: '',
    text_content: '',
    advanced: true,
    required: true,
    hidden: false,
    depends_on_field: '',
    depends_on_values_text: '',
    sort_order: form.config_options.length + 1,
    markup_enabled: false,
    markup_mode: 'inherit',
    markup_multiplier: 1,
    markup_unit_price: 0,
    markup_extra_amount: 0,
  });
  configOptionSubItemRows.value = [createConfigSubItemRow({}, 0)];
}

function createConfigSubItemRow(item: Record<string, unknown> = {}, index = 0): ConfigOptionSubItemFormRow {
  const pricing = toPlainRecord(item.pricing);
  const monthlyPrice = item.monthly_price ?? item.monthly ?? pricing.monthly ?? pricing.month ?? '';
  return {
    uid: String(item.uid || `config-subitem-${Date.now()}-${index}-${Math.random().toString(36).slice(2)}`),
    name: String(item.label || item.option_name || item.name || '').trim(),
    // 传参值取上游真实提交值（value），其次才是 option_name_first。
    // 上游 sub 只有自增 id，option_name_first 在旧数据里等于 id；
    // 若优先取它，本地一保存就会把 sub id 当参数写回 parameter，上游无法识别。
    value: String(item.value ?? item.option_name_first ?? '').trim(),
    monthly_price:
      monthlyPrice === '' || monthlyPrice === undefined || monthlyPrice === null ? '0.00' : String(monthlyPrice),
    setup_fee: item.setup_fee ? String(item.setup_fee) : '',
    coefficient: item.coefficient ? String(item.coefficient) : '',
    sort_order: Number(item.sort_order || index + 1),
  };
}

function addConfigSubItemRow() {
  configOptionSubItemRows.value.push(createConfigSubItemRow({}, configOptionSubItemRows.value.length));
}

function removeConfigSubItemRow(index: number) {
  if (configOptionSubItemRows.value.length <= 1) return;
  configOptionSubItemRows.value.splice(index, 1);
}

function handleConfigOptionModeChange(value: SelectValue) {
  const mode = String(value || 'select');
  configOptionForm.option_mode = normalizeModeValue(mode);
  if (configOptionForm.option_mode === 'select' && configOptionSubItemRows.value.length === 0) {
    configOptionSubItemRows.value = [createConfigSubItemRow({}, 0)];
  }
}

function normalizeModeValue(mode: string): ConfigOptionEditMode {
  return mode === 'range' || mode === 'text' ? mode : 'select';
}

function openConfigOptionDialog(row?: ConfigOptionRecord, index = -1) {
  configOptionEditingIndex.value = index;
  if (row) {
    const markup = normalizeMarkup(row.markup);
    const mode = normalizeConfigOptionMode(row);
    Object.assign(configOptionForm, {
      name: row.name || row.option_name || '',
      field: row.field || '',
      option_mode: mode,
      parameter: row.parameter || '',
      sub_items_text: '',
      description: String(row.description || '').trim(),
      suffix_text: String(row.suffix_text || '').trim(),
      qty_minimum: toNumber(row.qty_minimum),
      qty_maximum: toNumber(row.qty_maximum),
      qty_step: Math.max(1, toNumber(row.qty_step ?? row.qty_stage, 1)),
      unit: String(row.unit || row.suffix_text || '').trim(),
      default_value: toNumber(row.default_value),
      submit_field: String(row.submit_field || row.field || '').trim(),
      text_content: String(row.text_content || '').trim(),
      advanced: Boolean(row.advanced ?? true),
      required: Boolean(row.required ?? true),
      hidden: Boolean(row.hidden ?? false),
      discount_exempt: Boolean(row.discount_exempt ?? false),
      depends_on_field: String(toPlainRecord(row.depends_on).field || '').trim(),
      depends_on_values_text: Array.isArray(toPlainRecord(row.depends_on).values)
        ? (toPlainRecord(row.depends_on).values as unknown[]).map((value) => String(value)).join(',')
        : '',
      sort_order: Number(row.sort_order || index + 1),
      markup_enabled: markup.enabled,
      markup_mode: markup.mode,
      markup_multiplier: markup.multiplier,
      markup_unit_price: markup.unit_price,
      markup_extra_amount: markup.extra_amount,
    });
    // 文字提示项的文案可能只存在于 parameter / 子项里，载入时兜底回填，
    // 否则打开弹窗是一片空白，管理员不知道上游同步下来的提示是什么。
    if (configOptionForm.option_mode === 'text' && !configOptionForm.text_content) {
      configOptionForm.text_content = resolveTextContentFallback(row);
    }
    const sourceSubItems =
      Array.isArray(row.sub_items) && row.sub_items.length ? row.sub_items : Array.isArray(row.sub) ? row.sub : [];
    const rowSubItems = sourceSubItems.length
      ? sourceSubItems.map((item) => toPlainRecord(item))
      : parseConfigSubItems(String(row.parameter || ''));
    configOptionSubItemRows.value = rowSubItems.length
      ? rowSubItems.map((item, itemIndex) => createConfigSubItemRow(item, itemIndex))
      : [createConfigSubItemRow({}, 0)];
  } else {
    resetConfigOptionForm();
  }
  configOptionDialogVisible.value = true;
}

/**
 * 判定配置项是否区间型（滑块/数量）。
 *
 * 数值集合对齐后端与购买页；额外兼容 option_type='quantity' 这种历史字符串写法
 * （Number('quantity') 是 NaN，落在集合外），避免存量数据打开编辑页时
 * 被降级成单选、丢掉原本的区间语义。
 */
function isRangeOptionType(value: unknown): boolean {
  if (
    String(value ?? '')
      .trim()
      .toLowerCase() === 'quantity'
  ) {
    return true;
  }
  return RANGE_OPTION_TYPES.includes(Number(value));
}

/**
 * 配置项呈现类型归一化。
 *
 * 上游同步的 range 项带 option_mode='range'，option_type 落在区间型数值集合
 * [4,7,9,11,14,15,16,17,18,19] 里；历史数据里还存在 option_type='quantity'
 * 这种字符串写法。两者都要识别成 range，否则数据范围会被当成单选子项编辑。
 * 提示项（text）优先级最高：它常与真实规格项共用 field，不能被类型推断覆盖。
 */
function normalizeConfigOptionMode(row: ConfigOptionRecord): ConfigOptionEditMode {
  const mode = String(row.option_mode || '').trim();
  if (mode === 'text' || mode === 'range' || mode === 'select') {
    return mode;
  }
  if (row.text_content) {
    return 'text';
  }
  if (isRangeOptionType(row.option_type) || toNumber(row.qty_maximum) > 0) {
    return 'range';
  }
  return 'select';
}

function resolveTextContentFallback(row: ConfigOptionRecord): string {
  const sourceSubItems = Array.isArray(row.sub_items) && row.sub_items.length ? row.sub_items : row.sub;
  const firstSub = Array.isArray(sourceSubItems) ? toPlainRecord(sourceSubItems[0]) : {};
  const fromSub = String(firstSub.option_name || firstSub.label || firstSub.version || '').trim();
  if (fromSub) {
    return fromSub;
  }
  const firstPair = String(row.parameter || '').split(',')[0] || '';
  const parts = firstPair.split('|');
  return String(parts[1] ?? parts[0] ?? '').trim();
}

function toNumber(value: unknown, fallback = 0): number {
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : fallback;
}

function parseConfigSubItems(rawValue: string) {
  return rawValue
    .split(',')
    .map((item) => item.trim())
    .filter(Boolean)
    .map((item, index) => {
      const idx = item.indexOf('|');
      const value = idx >= 0 ? item.slice(0, idx).trim() : item.trim();
      const label = idx >= 0 ? item.slice(idx + 1).trim() : '';
      return { value: value || label, label: label || value, sort_order: index + 1 };
    });
}

function buildConfigSubItemsFromRows() {
  const rows = configOptionSubItemRows.value
    .map((row, index) => ({
      ...row,
      name: row.name.trim(),
      value: row.value.trim(),
      sort_order: Number(row.sort_order || index + 1),
      monthly_price: String(row.monthly_price ?? '').trim(),
    }))
    .filter((row) => row.name || row.value);

  const invalidRow = rows.find((row) => !row.name || !row.value);
  if (invalidRow) {
    throw new Error(t('products.catalog.configItemsIncomplete'));
  }

  return rows.map((row, index) => {
    const monthlyAmount = Number(row.monthly_price || 0);
    return {
      id: row.value || index,
      value: row.value,
      label: row.name,
      option_name: row.name,
      option_name_first: row.value,
      monthly: Number.isFinite(monthlyAmount) ? monthlyAmount.toFixed(2) : '0.00',
      monthly_price: Number.isFinite(monthlyAmount) ? monthlyAmount.toFixed(2) : '0.00',
      pricing: { monthly: Number.isFinite(monthlyAmount) ? monthlyAmount.toFixed(2) : '0.00' },
      sort_order: row.sort_order || index + 1,
      hidden: 0,
    };
  });
}

function submitConfigOption() {
  const name = configOptionForm.name.trim();
  const field = configOptionForm.field.trim();
  const mode = normalizeModeValue(configOptionForm.option_mode);
  if (!name || !field) {
    MessagePlugin.warning(t('products.edit.configNameFieldRequired'));
    return;
  }
  let subItems: ReturnType<typeof buildConfigSubItemsFromRows> = [];
  try {
    subItems = mode === 'select' ? buildConfigSubItemsFromRows() : [];
  } catch (error) {
    MessagePlugin.warning(errorMessage(error, t('products.catalog.checkConfigItems')));
    return;
  }
  const parameter = subItems.length
    ? subItems.map((item) => `${item.value}|${item.label}`).join(',')
    : configOptionForm.parameter.trim();
  if (mode === 'select' && !parameter) {
    MessagePlugin.warning(t('products.edit.configValueRequired'));
    return;
  }
  if (mode === 'text' && !configOptionForm.text_content.trim()) {
    MessagePlugin.warning(t('products.edit.configHintRequired'));
    return;
  }
  if (mode === 'range' && toNumber(configOptionForm.qty_maximum) <= 0) {
    MessagePlugin.warning(t('products.edit.qtyRangeMaxRequired'));
    return;
  }

  configOptionSubmitting.value = true;

  const qtyStep = Math.max(1, toNumber(configOptionForm.qty_step, 1));
  const payload: ConfigOptionRecord = {
    uid: `${field}-${Date.now()}`,
    source: 'manual',
    field,
    name,
    option_name: name,
    option_mode: mode,
    // option_type 必须存下游真正认的类型值，不能自造字符串。
    //
    // 计价层（HandlesOrderCalculation::RANGE_TYPES）、展示层
    // （ProductConfigOptionPresenter::RANGE_OPTION_TYPES）、购买页
    // （QTY_OPTION_TYPES）都按 (int) 比对 [4,7,9,11,14,15,16,17,18,19]，
    // 而 (int)'quantity' 是 0：新建的数量范围配置项在购买页会被判成
    // 非数量项、渲染成没有子项的单选（options 为空），用户根本选不了数量。
    //
    // 取值沿用官方映射（ZProductService::mapConfigOptionType）：
    // 4=quantity 数量型、1=dropdown 选择型。
    // text 仍存 0：提示项靠 option_mode=text 判定，不参与任何 option_type 分支，
    // 填 5 会被上游的 isOsConfigItem() 误认成操作系统项。
    option_type: mode === 'range' ? 4 : mode === 'text' ? 0 : 1,
    parameter,
    sub: subItems,
    sub_items: subItems,
    range_pricing: [],
    markup: mode === 'text' ? null : buildMarkupPayload(),
    description: configOptionForm.description.trim(),
    suffix_text: configOptionForm.suffix_text.trim(),
    qty_minimum: mode === 'range' ? toNumber(configOptionForm.qty_minimum) : 0,
    qty_maximum: mode === 'range' ? toNumber(configOptionForm.qty_maximum) : 0,
    qty_step: mode === 'range' ? qtyStep : 1,
    qty_stage: mode === 'range' ? qtyStep : 1,
    unit: mode === 'range' ? configOptionForm.unit.trim() : '',
    default_value: mode === 'range' ? toNumber(configOptionForm.default_value) : '',
    submit_field: configOptionForm.submit_field.trim() || field,
    text_content: mode === 'text' ? configOptionForm.text_content.trim() : '',
    advanced: Boolean(configOptionForm.advanced),
    required: mode === 'text' ? false : Boolean(configOptionForm.required),
    hidden: Boolean(configOptionForm.hidden),
    // 配置项级 is_discount（对齐魔方）：弹窗里勾选的豁免标记要带回行数据
    discount_exempt: Boolean(configOptionForm.discount_exempt),
    // 配置项联动：两个输入都有值才写键（空 = 无联动）
    ...(buildDependsOnPayload() ? { depends_on: buildDependsOnPayload() } : {}),
    sort_order: Number(configOptionForm.sort_order || form.config_options.length + 1),
  };
  if (configOptionEditingIndex.value >= 0) {
    form.config_options.splice(configOptionEditingIndex.value, 1, payload);
  } else {
    form.config_options.push(payload);
  }
  configOptionDialogVisible.value = false;
  configOptionSubmitting.value = false;
}

function removeConfigOption(index: number) {
  form.config_options.splice(index, 1);
}

/**
 * 配置项列表的类型标签。
 *
 * 直接显示 option_mode 会出现「select」这种内部值，且 range 项看不出滑块范围，
 * 提示项也看不出是段购买须知文案，这里翻译成人能读懂的说明。
 */
function configOptionModeLabel(item: ConfigOptionRecord): string {
  const mode = normalizeConfigOptionMode(item);
  if (mode === 'text') {
    return t('products.catalog.optionModeTextHint');
  }
  if (mode === 'range') {
    const min = toNumber(item.qty_minimum);
    const max = toNumber(item.qty_maximum);
    const unit = String(item.unit || '').trim();
    const range = max > 0 ? `${min}~${max}${unit}` : t('products.catalog.rangePending');
    return t('products.catalog.rangeLabel', { range });
  }
  return t('products.catalog.optionModeSingle');
}

async function pullConfigTemplate() {
  const supplierId = form.supplier_id;
  const upstreamProductId = form.upstream_product_id;
  if (!supplierId || !upstreamProductId) {
    MessagePlugin.warning(t('products.edit.supplierBindingRequired'));
    return;
  }
  configTemplateLoading.value = true;
  try {
    const response = await supplierApi.productConfigTemplate(supplierId, upstreamProductId);
    const options = Array.isArray(response.config_options) ? response.config_options : [];
    form.config_options = normalizeConfigOptions(options);
    MessagePlugin.success(t('products.edit.templatesLoaded'));
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('products.catalog.pullTemplateFailed')));
  } finally {
    configTemplateLoading.value = false;
  }
}

// --- Submit ---
async function submit() {
  const validateResult = await formRef.value?.validate?.();
  if (validateResult !== true) return;
  if (!hasPositivePrice()) {
    activeSection.value = 'pricing';
    MessagePlugin.warning(t('products.edit.cyclePriceRequired'));
    return;
  }
  // 购买约束的前端校验：字符集「至少选一」与魔方 password_rule_* / host_rule_* 同口径
  if (Number(form.password_rule_enabled) === 1 && form.password_rule_charsets.length === 0) {
    activeSection.value = 'basic';
    MessagePlugin.warning(t('products.edit.passwordCharsetRequired'));
    return;
  }
  if (form.hostname_charsets.length === 0) {
    activeSection.value = 'basic';
    MessagePlugin.warning(t('products.edit.hostnameCharsetRequired'));
    return;
  }
  submitting.value = true;
  try {
    const group = findProductGroupByKey(categoryOptions.value, form.selected_product_group_key);
    const groupPayload = productGroupPayload(group);
    // 兜底拦截：即使分类树里出现了未标 disabled 的非三级叶子（老缓存/接口异常），
    // 也不要把它发给后端换一个「参数验证失败」。这里直接说清楚要选三级分类。
    if (!Number(groupPayload.third_product_group_id || 0)) {
      activeSection.value = 'detail';
      MessagePlugin.warning(t('products.edit.thirdCategoryRequired'));

      return;
    }
    const payload = {
      custom_display_name: resolveCustomDisplayNamePayload(),
      ...groupPayload,
      pricing: {
        monthly: form.monthly_price,
        quarterly: form.quarterly_price,
        semiannually: form.semiannually_price,
        annually: form.annually_price,
      },
      auto_setup: form.auto_setup,
      status: form.status,
      console_template: form.console_template,
      upstream_binding: {
        supplier_id: form.supplier_id || undefined,
        upstream_product_id: form.upstream_product_id || undefined,
      },
      config_options: serializeConfigOptions(form.config_options),
      product_discount_group_id: form.product_discount_group_id || null,
      // 留空提交空串，后端落库为 null 并回落到按规格自动生成
      description: form.description,
      // 后端对这几列是「无条件写默认值」，编辑页必须原样回传，
      // 否则保存一次就把库存/设置费/排序/试用全部重置
      stock: Number(form.stock),
      allow_qty: Number(form.allow_qty),
      setup_fee: Number(form.setup_fee),
      setup_fees: buildSetupFeesPayload(),
      pay_type: form.pay_type,
      referral_reward_rate: String(form.referral_reward_rate).trim() === '' ? null : Number(form.referral_reward_rate),
      sort_order: Number(form.sort_order),
      trial_enabled: Number(form.trial_enabled),
      trial_days: Number(form.trial_days),
      trial_price: Number(form.trial_price),
      trial_once_per_user: Number(form.trial_once_per_user),
      trial_cycle_type: form.trial_cycle_type,
      trial_max_per_user: Number(form.trial_max_per_user),
      trial_num_rule: Number(form.trial_num_rule),
      trial_conditions: form.trial_conditions,
      purchase_requires: buildPurchaseRequiresPayload(),
    };
    if (isEdit.value) {
      await productApi.update(productId.value, payload);
      MessagePlugin.success(t('products.edit.updated'));
    } else {
      await productApi.create(payload);
      MessagePlugin.success(t('products.edit.created'));
    }
    // 目录列表与编辑页自身都被 keep-alive 缓存：登记脏标记，
    // 返回列表时重拉；再次进入同一编辑路径时重新加载详情
    listInvalidation.invalidate('AdminProducts');
    listInvalidation.invalidate('AdminProductEdit');
    goBack();
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('products.catalog.saveProductFailed')));
  } finally {
    submitting.value = false;
  }
}

/**
 * 组装 purchase_requires：新键取表单，不在表单里的旧键从加载快照原样带回。
 * password_rule_enabled 关闭或字符集为空时不提交 provision_credential_rule（后端不写键，
 * 开通时走系统默认口令）；主机名字符集同理。
 */
/**
 * 组装每周期独立初装费：填了值才提交该周期键；全空返回 undefined
 * （后端不写键，所有周期回落全局 setup_fee）。
 */
function buildSetupFeesPayload(): Record<string, string> | undefined {
  const fees: Record<string, string> = {};
  for (const cycle of ['monthly', 'quarterly', 'semiannually', 'annually'] as const) {
    const raw = String(form.setup_fees[cycle] ?? '').trim();
    if (raw !== '' && Number(raw) >= 0) {
      fees[cycle] = Number(raw).toFixed(2);
    }
  }

  return Object.keys(fees).length > 0 ? fees : undefined;
}

function buildPurchaseRequiresPayload(): Record<string, unknown> {
  const payload: Record<string, unknown> = {
    ...loadedPurchaseRequires,
    max_per_user: Number(form.max_per_user) || 0,
    max_per_user_rule: Number(form.max_per_user) > 0 ? form.max_per_user_rule : 'active',
  };

  if (Number(form.password_rule_enabled) === 1 && form.password_rule_charsets.length > 0) {
    payload.provision_credential_rule = {
      enabled: true,
      length: Number(form.password_rule_length) || 13,
      uppercase: form.password_rule_charsets.includes('uppercase'),
      lowercase: form.password_rule_charsets.includes('lowercase'),
      digits: form.password_rule_charsets.includes('digits'),
      special: form.password_rule_charsets.includes('special'),
    };
  } else {
    delete payload.provision_credential_rule;
  }

  if (form.hostname_charsets.length > 0) {
    payload.provision_hostname_charset = {
      uppercase: form.hostname_charsets.includes('uppercase'),
      lowercase: form.hostname_charsets.includes('lowercase'),
      digits: form.hostname_charsets.includes('digits'),
    };
  } else {
    delete payload.provision_hostname_charset;
  }

  return payload;
}

function resolveDiscountGroupId(source: ProductRecord | null) {
  const group = source?.product_discount_group as { id?: number | string } | null | undefined;
  return Number(source?.product_discount_group_id ?? group?.id ?? 0) || null;
}

function resolveDisplayName(source?: Record<string, unknown> | null) {
  return String(
    // 自定义名优先：虚拟主机这类没有 CPU/内存规格的商品，派生名会退化成
    // 「未配置规格 #ID」。若把组合派生名排在前面，编辑页名称框会显示那串兜底文案，
    // 保存时又被当成「与默认值相同」提交 null，把用户起的名字清掉。
    source?.custom_display_name ||
      source?.product_display_name ||
      source?.product_spec_display ||
      source?.cpu_memory_display ||
      source?.display_name ||
      source?.name ||
      '',
  ).trim();
}

function resolveCustomDisplayNamePayload() {
  const value = String(form.display_name || '').trim();
  if (!value) return null;
  const defaultDisplayName = String(form.product_spec_display || '').trim();
  return defaultDisplayName && value === defaultDisplayName ? null : value;
}

function goBack() {
  router.push({ name: 'AdminProductCatalog' });
}
</script>
<style lang="less" scoped>
.product-edit-field-hint {
  display: block;
  margin-top: 2px;
  color: var(--td-text-color-placeholder);
  font-size: 12px;
}

.product-edit-trial-block,
.product-edit-constraints-block {
  margin-top: var(--td-comp-margin-l);
  padding-top: var(--td-comp-margin-l);
  border-top: 1px dashed var(--td-component-stroke);
}

.product-edit-trial-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--td-comp-margin-s);
  margin-bottom: 4px;

  strong {
    font-size: 14px;
    font-weight: 600;
  }
}

.product-edit-trial-conditions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 16px;
}

.product-edit-trial-hint {
  margin: 0 0 var(--td-comp-margin-m);
  color: var(--td-text-color-placeholder);
  font-size: 12px;
}

.product-edit-page {
  display: flex;
  flex-direction: column;
  width: 100%;
  padding: var(--td-comp-paddingTB-l) var(--td-comp-paddingLR-l);
  gap: var(--td-comp-margin-m);
}

.product-edit-toolbar {
  display: flex;
  align-items: center;
  gap: var(--td-comp-margin-s);
  min-height: 32px;

  h2 {
    margin: 0;
    color: var(--td-text-color-primary);
    font-size: var(--td-font-size-size-5, 18px);
    font-weight: 600;
    line-height: 26px;
  }
}

.product-edit-card {
  overflow: hidden;
  border: 1px solid var(--td-component-border);
  border-radius: var(--td-radius-medium);
  background: var(--td-bg-color-container);
}

.product-edit-layout {
  display: grid;
  grid-template-columns: 220px minmax(0, 1fr);
  min-height: min(640px, calc(100vh - 220px));
}

.product-edit-nav {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-xs);
  border-right: 1px solid var(--td-component-border);
  padding: var(--td-comp-paddingTB-l) var(--td-comp-paddingLR-m);
  background: var(--td-bg-color-page);
}

.product-edit-nav-item {
  display: grid;
  grid-template-columns: 28px minmax(0, 1fr);
  align-items: center;
  gap: var(--td-comp-margin-s);
  width: 100%;
  min-height: 58px;
  border: 1px solid transparent;
  border-radius: var(--td-radius-default, 4px);
  padding: 8px 10px;
  background: transparent;
  color: var(--td-text-color-primary);
  cursor: pointer;
  text-align: left;
  transition:
    border-color 0.16s cubic-bezier(0.2, 0, 0, 1),
    background 0.16s cubic-bezier(0.2, 0, 0, 1),
    color 0.16s cubic-bezier(0.2, 0, 0, 1);

  &:hover {
    border-color: var(--td-component-border);
    background: var(--td-bg-color-container);
  }

  &.is-active {
    border-color: var(--td-brand-color-light);
    background: var(--td-brand-color-light);
    color: var(--td-brand-color);
    box-shadow: inset 3px 0 0 var(--td-brand-color);
  }
}

.product-edit-nav-index {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 24px;
  height: 24px;
  border-radius: var(--td-radius-small);
  background: var(--td-bg-color-container);
  color: var(--td-text-color-secondary);
  font-size: var(--td-font-size-size-1, 12px);
  font-weight: 600;
}

.product-edit-nav-item.is-active .product-edit-nav-index {
  background: var(--td-brand-color);
  color: var(--td-text-color-anti);
}

.product-edit-nav-copy {
  display: flex;
  flex-direction: column;
  min-width: 0;
  gap: 2px;

  strong,
  span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  strong {
    font-size: var(--td-font-size-size-3, 14px);
    font-weight: 600;
    line-height: 22px;
  }

  span {
    color: var(--td-text-color-secondary);
    font-size: var(--td-font-size-size-1, 12px);
    line-height: 18px;
  }
}

.product-edit-main {
  min-width: 0;
  padding: 28px 32px;
}

.product-edit-form {
  width: 100%;
  max-width: 1120px;
}

.product-edit-section {
  min-width: 0;
}

.product-edit-section-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--td-comp-margin-m);
  margin-bottom: var(--td-comp-margin-l);
}

.product-edit-section-title {
  margin: 0 0 var(--td-comp-margin-l);
  color: var(--td-text-color-primary);
  font-size: var(--td-font-size-size-4, 16px);
  font-weight: 600;
  line-height: 24px;
}

.product-edit-section-hint {
  margin: 0 0 var(--td-comp-margin-l);
  color: var(--td-text-color-placeholder);
  font-size: var(--td-font-size-size-2, 12px);
  line-height: 20px;
}

.product-edit-section-head .product-edit-section-title {
  margin-bottom: 0;
}

.product-edit-section-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-s);
  justify-content: flex-end;
}

.product-edit-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(260px, 1fr));
  gap: 2px 32px;
}

.product-edit-tip {
  margin: -8px 0 var(--td-comp-margin-l);
  color: var(--td-text-color-secondary);
  font-size: var(--td-font-size-size-2, 13px);
  line-height: 20px;
}

/* 「同步到其他周期」的结果：覆盖与跳过各一组，逐条列出来才看得出哪档被跳过 */
.product-edit-pricing-sync-result {
  margin-bottom: var(--td-comp-margin-l);
}

.product-edit-pricing-sync-result__title {
  font-weight: 600;
}

.product-edit-pricing-sync-result__list {
  margin: 6px 0 0;
  padding-left: 18px;
  line-height: 1.7;
}

.product-edit-interface-panel {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.product-edit-supplier-product-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: var(--td-comp-margin-s);
  width: 100%;

  > .t-cascader {
    min-width: 0;
  }
}

:deep(.product-edit-supplier-product-popup .t-popup__content) {
  width: min(760px, calc(100vw - 32px));
  max-width: calc(100vw - 32px);
}

:deep(.product-edit-supplier-product-popup .t-cascader__panel) {
  width: 100%;
}

:deep(.product-edit-supplier-product-popup .t-cascader__menu) {
  box-sizing: border-box;
  flex: 0 0 36%;
  min-width: 0;
  width: 36%;
}

:deep(.product-edit-supplier-product-popup .t-cascader__menu:last-child) {
  flex-basis: 64%;
  width: 64%;
}

:deep(.product-edit-supplier-product-popup .t-cascader__menu:only-child) {
  flex-basis: 100%;
  width: 100%;
}

.product-edit-interface-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(220px, 1fr));
  gap: 2px 32px;
}

.product-edit-switch-line {
  display: inline-flex;
  align-items: center;
  min-height: 32px;
  gap: var(--td-comp-margin-s);
  color: var(--td-text-color-primary);
  font-size: var(--td-font-size-size-2, 13px);
}

.product-edit-config-panel {
  min-width: 0;
  border: 1px solid var(--td-component-border);
  border-radius: var(--td-radius-default, 4px);
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  background: var(--td-bg-color-container);
}

.product-edit-config-count {
  margin-bottom: var(--td-comp-margin-m);
  color: var(--td-text-color-secondary);
  font-size: var(--td-font-size-size-2, 13px);
  line-height: 20px;
}

.product-edit-config-list {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-s);
}

.product-edit-config-list article {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: var(--td-comp-margin-m);
  align-items: center;
  border: 1px solid var(--td-component-border);
  border-radius: var(--td-radius-default, 4px);
  padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-m);
  background: var(--td-bg-color-container);

  &:hover {
    border-color: var(--td-brand-color-light);
    background: var(--td-bg-color-container-hover);
  }

  > div:first-child {
    display: flex;
    flex-direction: column;
    min-width: 0;
    gap: 3px;
  }

  strong,
  span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  strong {
    color: var(--td-text-color-primary);
    font-weight: 600;
  }

  span {
    color: var(--td-text-color-secondary);
    font-size: var(--td-font-size-size-1, 12px);
  }
}

.product-edit-supplier-option {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: var(--td-comp-margin-m);
  align-items: center;
  width: 100%;

  span:first-child {
    overflow: hidden;
    color: var(--td-text-color-primary);
    font-weight: 500;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  span:last-child {
    color: var(--td-text-color-secondary);
    font-size: var(--td-font-size-size-1, 12px);
  }
}

.product-edit-footer {
  display: flex;
  justify-content: flex-end;
  gap: var(--td-comp-margin-s);
  border-top: 1px solid var(--td-component-border);
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-xl);
  background: var(--td-bg-color-container);
}

.product-edit-form :deep(.t-form__item) {
  margin-bottom: var(--td-comp-margin-l);
}

.product-edit-form :deep(.t-form__label) {
  color: var(--td-text-color-primary);
}

// Config option dialog styles
.config-option-basic-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0 24px;
}

.config-subitem-table {
  margin-top: 16px;
}

// 数量范围（滑块）面板
.config-range-panel {
  margin-top: 16px;
  padding: 12px 16px;
  border: 1px solid var(--td-component-border);
  border-radius: 6px;
  background: var(--td-component-bg);
}

.config-range-head {
  display: flex;
  align-items: baseline;
  gap: var(--td-comp-margin-s);
  margin-bottom: 12px;
}

.config-range-hint {
  font-size: 12px;
  color: var(--td-text-color-placeholder);
}

.config-range-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 0 24px;
}

.config-option-mode-tip {
  margin-top: var(--td-comp-margin-s);
}

.config-subitem-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
}

.config-subitem-grid {
  display: grid;
  grid-template-columns: 1fr 0.65fr 0.6fr 0.6fr 0.42fr 56px 32px;
  gap: 8px;
  align-items: center;
  margin-bottom: 8px;

  &--header {
    font-size: 12px;
    color: var(--td-text-color-placeholder);
    padding-bottom: 4px;
    border-bottom: 1px solid var(--td-component-border);
  }
}

.config-option-linkage-row {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px;
}

.config-option-linkage-hint {
  margin: 0 0 12px;
  font-size: 12px;
  color: var(--td-text-color-secondary);
}

.config-option-footer-row {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0 24px;
  margin-top: 16px;
  padding-top: 16px;
  border-top: 1px solid var(--td-component-border);
}

.config-option-markup-panel {
  margin-top: 16px;
  padding: 12px 16px;
  border: 1px solid var(--td-component-border);
  border-radius: 6px;
  background: var(--td-component-bg);
}

.config-option-markup-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;

  strong {
    margin-right: 8px;
  }
}

.config-option-markup-hint {
  font-size: 12px;
  color: var(--td-text-color-placeholder);
}

.config-option-markup-body {
  margin-top: 12px;
}

.config-option-markup-tip {
  margin: 10px 0 4px;
  font-size: 12px;
  line-height: 1.6;
  color: var(--td-text-color-secondary);
}

.config-option-markup-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
  gap: 0 16px;
  margin-top: 8px;
}

@media (width <= 1024px) {
  .product-edit-layout {
    grid-template-columns: 1fr;
    min-height: 0;
  }

  .product-edit-nav {
    flex-direction: row;
    overflow-x: auto;
    border-right: 0;
    border-bottom: 1px solid var(--td-component-border);
    padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  }

  .product-edit-console-template-field {
    display: grid;
    gap: var(--td-comp-margin-s);
    width: 100%;
  }

  .product-edit-console-template-field .t-select {
    max-width: 28rem;
  }

  .product-edit-console-template-field span {
    color: var(--td-text-color-secondary);
    font-size: var(--td-font-size-size-2, 13px);
    line-height: 20px;
  }

  .product-edit-nav-item {
    min-width: 160px;
  }

  .product-edit-main {
    padding: var(--td-comp-paddingTB-l) var(--td-comp-paddingLR-l);
  }

  .product-edit-form {
    max-width: none;
  }
}

@media (width <= 768px) {
  :deep(.product-edit-supplier-product-popup .t-popup__content) {
    width: calc(100vw - 24px);
    max-width: calc(100vw - 24px);
  }

  .product-edit-page {
    padding: 12px;
  }

  .product-edit-toolbar {
    flex-wrap: wrap;
  }

  .product-edit-main {
    padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  }

  .product-edit-grid,
  .product-edit-interface-grid {
    grid-template-columns: 1fr;
  }

  .product-edit-section-head {
    align-items: stretch;
    flex-direction: column;
  }

  .product-edit-section-actions {
    justify-content: flex-start;
  }

  .product-edit-supplier-product-row {
    grid-template-columns: 1fr;
  }

  .product-edit-config-list article {
    grid-template-columns: 1fr;
  }

  .product-edit-footer {
    padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  }

  .product-edit-footer .t-button {
    flex: 1;
  }

  .config-option-basic-grid,
  .config-option-footer-row,
  .config-range-grid {
    grid-template-columns: 1fr;
  }

  .config-subitem-table {
    overflow-x: auto;
  }

  .config-subitem-grid {
    min-width: 640px;
  }
}
</style>
