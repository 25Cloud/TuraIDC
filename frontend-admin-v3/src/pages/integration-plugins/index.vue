.plugin-next-step-link { cursor: pointer; font-weight: 600; text-decoration: underline; }
<template>
  <div class="integration-plugins-page">
    <!-- 页内 tab 条：侧栏「集成与自动化 → 插件」只留一个入口（人机验证），
         8 个插件域在页内切换；切换即导航到各自的 /admin/integration-plugins/<domain> 路由。 -->
    <t-tabs :value="activeDomain" class="plugins-tabs" @change="handleDomainChange">
      <t-tab-panel v-for="item in domainTabs" :key="item.value" :value="item.value" :label="item.label" />
    </t-tabs>

    <!-- 上游面板的两个系统开关：与插件配置表单共用同一套字段结构，
         说明独占一行并限宽，不再被拉成整屏一条 1100px 的长句 -->
    <t-card v-if="activeDomain === 'upstream'" :bordered="false" class="upstream-panel-settings-card">
      <div class="admin-field-grid">
        <div class="admin-field admin-field--switch">
          <span class="admin-field__label">{{ $t('plugins.upstream.originCheckTitle') }}</span>
          <div class="admin-field__control">
            <t-switch
              v-model="originCheckEnabled"
              :loading="panelSettingsLoading || originCheckSaving"
              :disabled="!canManageSettings"
              @change="saveOriginCheck"
            />
          </div>
          <p class="admin-field__desc">{{ $t('plugins.upstream.originCheckHint') }}</p>
        </div>

        <div class="admin-field admin-field--switch">
          <span class="admin-field__label">{{ $t('plugins.upstream.panelPreloadTitle') }}</span>
          <div class="admin-field__control">
            <t-switch
              v-model="areaPreloadAllEnabled"
              :loading="panelSettingsLoading || areaPreloadAllSaving"
              :disabled="!canManageSettings"
              @change="saveAreaPreloadAll"
            />
          </div>
          <p class="admin-field__desc">{{ $t('plugins.upstream.panelPreloadHint') }}</p>
        </div>
      </div>
    </t-card>

    <t-card :bordered="false">
      <div class="plugins-toolbar">
        <t-space>
          <t-button v-if="canManagePlugins" theme="primary" :loading="scanning" @click="scanPlugins">
            {{ $t('plugins.index.scan') }}
          </t-button>
          <t-button v-if="activeDomain === 'payment'" variant="outline" @click="paymentMethodsVisible = true">
            {{ $t('plugins.methods.open') }}
          </t-button>
        </t-space>
        <admin-view-mode-switch v-if="!isMobile" inline :mode="viewMode" @change="setViewMode" />
      </div>
    </t-card>

    <div v-if="initialLoading" class="plugins-state">
      <t-loading :text="$t('plugins.index.loading')" />
    </div>
    <data-state
      v-else-if="currentError && !hasCurrentDomainData"
      :error="true"
      :error-text="$t('plugins.index.loadListFailed')"
      :error-detail="currentError"
      :retry-text="$t('common.retry')"
      @retry="retryLoadPlugins"
    />
    <!-- 刷新目标域期间旧域卡片仍在 DOM 里：用 inert 让它们不可聚焦、不可操作，
         避免键盘用户在 mail 标签下触发人机验证卡片上的停用/删除。 -->
    <t-loading
      v-else
      :loading="refreshing"
      :text="$t('plugins.index.loading')"
      :inert="refreshing || undefined"
      class="plugins-content"
    >
      <t-empty v-if="plugins.length === 0" :description="$t('plugins.index.empty')" />
      <section v-else-if="isMobile || viewMode === 'card'" class="plugin-grid">
        <article v-for="plugin in plugins" :key="`${plugin.domain}:${plugin.slug}`" class="plugin-card">
          <div class="plugin-card__main">
            <div class="plugin-card__icon">
              {{ domainLabel(plugin.domain).slice(0, 1) }}
            </div>
            <div class="plugin-card__body">
              <div class="plugin-card__title">
                <strong>{{ plugin.name }}</strong>
                <t-tag
                  :theme="plugin.is_enabled ? 'success' : plugin.is_installed ? 'warning' : 'default'"
                  variant="light"
                >
                  {{ pluginStatusText(plugin) }}
                </t-tag>
              </div>
              <p>{{ plugin.slug }} / {{ plugin.key }}</p>
              <!-- 元信息与最近运行状态并成一行，卡片少一整行高度 -->
              <div class="plugin-meta">
                <span>{{ domainLabel(plugin.domain) }}</span>
                <span>v{{ plugin.version || '-' }}</span>
                <t-tag
                  v-if="plugin.latest_runtime_log"
                  size="small"
                  variant="light"
                  :theme="runtimeStatusTheme(plugin)"
                >
                  {{ latestRuntimeText(plugin) }}
                </t-tag>
              </div>
            </div>
          </div>

          <div class="plugin-actions">
            <plugin-actions
              :plugin="plugin"
              :action-loading="actionLoading"
              :can-manage="canManagePlugins"
              :can-test="canTestPlugins"
              :enable-reason="enableDisabledReason(plugin)"
              size="small"
              @install="installPlugin(plugin)"
              @config="openConfig(plugin)"
              @disable="disablePlugin(plugin)"
              @enable="enablePlugin(plugin)"
              @health="healthCheck(plugin)"
              @logs="openRuntimeLogs(plugin)"
              @channels="openChannels(plugin)"
              @delete="deletePlugin(plugin)"
            />
          </div>
        </article>
      </section>

      <t-card v-else :bordered="false" class="plugins-table-card">
        <t-table row-key="slug" :data="plugins" :columns="columns" hover table-layout="fixed">
          <template #name="{ row }">
            <div class="plugin-name-cell">
              <strong>{{ row.name }}</strong>
              <span>{{ row.slug }} / {{ row.key }}</span>
            </div>
          </template>
          <template #domain="{ row }">{{ domainLabel(row.domain) }}</template>
          <template #version="{ row }">v{{ row.version || '-' }}</template>
          <template #status="{ row }">
            <t-tag :theme="row.is_enabled ? 'success' : row.is_installed ? 'warning' : 'default'" variant="light">
              {{ pluginStatusText(row) }}
            </t-tag>
          </template>
          <template #runtime="{ row }">
            <t-tag v-if="row.latest_runtime_log" size="small" variant="light" :theme="runtimeStatusTheme(row)">
              {{ latestRuntimeText(row) }}
            </t-tag>
            <span v-else class="plugin-runtime-empty">{{ $t('plugins.index.runtimeNone') }}</span>
          </template>
          <template #actions="{ row }">
            <plugin-actions
              :plugin="row"
              :action-loading="actionLoading"
              :can-manage="canManagePlugins"
              :can-test="canTestPlugins"
              :enable-reason="enableDisabledReason(row)"
              size="small"
              @install="installPlugin(row)"
              @config="openConfig(row)"
              @disable="disablePlugin(row)"
              @enable="enablePlugin(row)"
              @health="healthCheck(row)"
              @logs="openRuntimeLogs(row)"
              @channels="openChannels(row)"
              @delete="deletePlugin(row)"
            />
          </template>
        </t-table>
      </t-card>
    </t-loading>

    <t-drawer
      v-model:visible="configVisible"
      size="560px"
      :header="currentPlugin ? currentPlugin.name + $t('plugins.index.manageSuffix') : $t('plugins.index.manageTitle')"
      :confirm-btn="
        canManagePlugins
          ? { content: $t('plugins.index.saveConfig'), loading: savingConfig, disabled: configLoading }
          : null
      "
      :cancel-btn="$t('plugins.index.close')"
      @confirm="saveConfig"
    >
      <div v-if="configLoading" class="plugin-config-loading">
        <t-loading :text="$t('plugins.index.loadingConfig')" />
      </div>
      <template v-else-if="currentPlugin">
        <div class="plugin-detail">
          <dl>
            <div>
              <dt>{{ $t('plugins.detail.directory') }}</dt>
              <dd>{{ currentPlugin.slug }}</dd>
            </div>
            <div>
              <dt>{{ $t('plugins.detail.businessKey') }}</dt>
              <dd>{{ currentPlugin.key }}</dd>
            </div>
            <div>
              <dt>{{ $t('plugins.detail.entryClass') }}</dt>
              <dd>{{ currentPlugin.entry_class || '-' }}</dd>
            </div>
            <div>
              <dt>{{ $t('plugins.detail.installedAt') }}</dt>
              <dd>{{ currentPlugin.installed_at || '-' }}</dd>
            </div>
          </dl>
        </div>

        <!-- 每个字段都是「标签一行 → 说明一行 → 控件一行」：
             抽屉只有 560px 宽，说明与控件挤同一行时两边都会被压成半截。 -->
        <div class="plugin-config-form">
          <template v-for="field in visibleSchema" :key="field.key">
            <!-- 可折叠分组标题：高级项默认收起，点击展开，避免管理员误改默认值 -->
            <button
              v-if="field.type === 'divider' && field.collapsible"
              type="button"
              class="plugin-config-section"
              :aria-expanded="!collapsedSections[field.key]"
              @click="toggleSection(field.key)"
            >
              <chevron-right-icon
                class="plugin-config-section__arrow"
                :class="{ 'is-expanded': !collapsedSections[field.key] }"
              />
              <span class="plugin-config-section__title">{{ fieldLabel(field) }}</span>
              <span class="plugin-config-section__hint">
                {{ collapsedSections[field.key] ? $t('plugins.index.expandConfig') : $t('plugins.index.collapse') }}
              </span>
            </button>
            <!-- 普通分隔与折叠标题同一视觉层级，只是没有折叠交互 -->
            <div v-else-if="field.type === 'divider'" class="plugin-config-divider">
              {{ fieldLabel(field) }}
            </div>
            <t-alert
              v-else-if="field.type === 'notice'"
              v-show="!isSectionCollapsed(field)"
              class="plugin-config-notice"
              :theme="noticeTheme(field)"
              :message="plainText(field.content || field.description || fieldLabel(field))"
            />
            <div v-else v-show="!isSectionCollapsed(field)" :class="fieldWrapperClass(field)">
              <span class="admin-field__label" :class="{ 'admin-field__label--required': field.required }">
                {{ fieldLabel(field) }}
              </span>
              <!-- description 就是「这个参数是什么、填什么格式、留空会怎样」，有就整行渲染 -->
              <p v-if="fieldDescription(field)" class="admin-field__desc">{{ fieldDescription(field) }}</p>
              <div class="admin-field__control" :class="fieldControlClass(field)">
                <t-switch
                  v-if="field.type === 'switch'"
                  v-model="configForm[field.key]"
                  :disabled="!canManagePlugins || field.disabled"
                />
                <t-select
                  v-else-if="field.type === 'select' || field.type === 'multi_select'"
                  v-model="configForm[field.key]"
                  :multiple="field.type === 'multi_select'"
                  :placeholder="fieldPlaceholder(field)"
                  :disabled="!canManagePlugins || field.disabled"
                  clearable
                >
                  <t-option
                    v-for="option in fieldOptions(field)"
                    :key="String(option.value)"
                    :label="option.label"
                    :value="option.value"
                  />
                </t-select>
                <t-radio-group
                  v-else-if="field.type === 'radio'"
                  v-model="configForm[field.key]"
                  :disabled="!canManagePlugins || field.disabled"
                >
                  <t-radio-button
                    v-for="option in fieldOptions(field)"
                    :key="String(option.value)"
                    :value="option.value"
                    :label="option.label"
                  />
                </t-radio-group>
                <t-checkbox-group
                  v-else-if="field.type === 'checkbox'"
                  v-model="configForm[field.key]"
                  :disabled="!canManagePlugins || field.disabled"
                >
                  <t-checkbox v-for="option in fieldOptions(field)" :key="String(option.value)" :value="option.value">
                    {{ option.label }}
                  </t-checkbox>
                </t-checkbox-group>
                <t-input-number
                  v-else-if="field.type === 'number'"
                  v-model="configForm[field.key]"
                  :min="field.min ?? 0"
                  :max="field.max"
                  :step="field.step"
                  :placeholder="fieldPlaceholder(field)"
                  :disabled="!canManagePlugins || field.disabled"
                  theme="column"
                />
                <t-input v-else-if="field.type === 'readonly'" :model-value="readonlyValue(field)" readonly />
                <div v-else-if="isSmtpAccountsField(field)" class="smtp-account-manager">
                  <div v-if="smtpAccounts.length" class="smtp-account-list">
                    <div
                      v-for="(account, index) in smtpAccounts"
                      :key="`${account.__index ?? 'new'}-${index}`"
                      class="smtp-account-item"
                    >
                      <div class="smtp-account-item__main">
                        <div class="smtp-account-item__title">
                          <strong>{{ account.host || '-' }}</strong>
                          <t-tag :theme="account.enabled === false ? 'default' : 'success'" variant="light">
                            {{ account.enabled === false ? $t('plugins.smtp.paused') : $t('plugins.smtp.enabled') }}
                          </t-tag>
                        </div>
                        <div class="smtp-account-item__meta">
                          <span>{{ account.username || '-' }}</span>
                          <span>{{ $t('plugins.smtp.port') }} {{ account.port || '-' }}</span>
                          <span>{{ account.encryption || $t('plugins.smtp.autoEncryption') }}</span>
                          <span>{{
                            account.password_configured || account.password
                              ? $t('plugins.smtp.passwordConfigured')
                              : $t('plugins.smtp.passwordNotConfigured')
                          }}</span>
                        </div>
                      </div>
                      <t-dropdown
                        v-if="smtpAccountActionOptions(account).length"
                        trigger="click"
                        placement="bottom-right"
                        :options="smtpAccountActionOptions(account)"
                        @click="handleSmtpAccountActionHandler(index)"
                      >
                        <t-button variant="text" shape="square">
                          <more-icon />
                        </t-button>
                      </t-dropdown>
                    </div>
                  </div>
                  <t-empty v-else :description="$t('plugins.smtp.empty')" />
                  <t-button
                    v-if="canManagePlugins"
                    variant="outline"
                    class="smtp-account-add"
                    @click="openSmtpAccountDialog()"
                  >
                    {{ $t('plugins.smtp.addAccount') }}
                  </t-button>
                </div>
                <secret-input
                  v-else-if="isSecretTextareaField(field)"
                  v-model="configForm[field.key]"
                  multiline
                  :autosize="{ minRows: textareaMinRows(field), maxRows: 10 }"
                  :has-value="fieldHasSecretValue(field)"
                  :placeholder="fieldPlaceholder(field)"
                  :disabled="!canManagePlugins || field.disabled"
                  :reset-key="`plugin:${currentPlugin?.id || 'new'}:${field.key}`"
                  :can-reveal="canRevealPluginSecrets"
                  :reveal="() => revealPluginSecret(field)"
                  @edited-change="(value: boolean) => (editedSecretKeys[field.key] = value)"
                  @reveal-error="
                    (error: unknown) => MessagePlugin.error(errorMessage(error, t('plugins.index.revealSecretFailed')))
                  "
                />
                <t-textarea
                  v-else-if="field.type === 'textarea' || field.type === 'json'"
                  v-model="configForm[field.key]"
                  :autosize="{ minRows: textareaMinRows(field), maxRows: 10 }"
                  :placeholder="fieldPlaceholder(field)"
                  :disabled="!canManagePlugins || field.disabled"
                />
                <t-input
                  v-else-if="isSecretInputField(field)"
                  :model-value="secretInputDisplayValue(field)"
                  :type="secretInputType(field)"
                  :placeholder="fieldPlaceholder(field)"
                  :disabled="!canManagePlugins || field.disabled"
                  @focus="handleSecretFocus(field)"
                  @update:model-value="(value: string) => handleSecretInput(field, value)"
                >
                  <template v-if="fieldHasSecretValue(field) && canRevealPluginSecrets" #suffix-icon>
                    <span class="plugin-secret-toggle" @click.stop="toggleSecretVisibility(field)">
                      <browse-off-icon v-if="isSecretVisible(field)" />
                      <browse-icon v-else />
                    </span>
                  </template>
                </t-input>
                <t-input
                  v-else
                  v-model="configForm[field.key]"
                  :type="inputType(field)"
                  :placeholder="fieldPlaceholder(field)"
                  :disabled="!canManagePlugins || field.disabled"
                />
              </div>
            </div>
          </template>
        </div>
      </template>
      <t-alert
        v-if="showNextStepHint && currentPlugin?.domain === 'upstream'"
        theme="success"
        :message="$t('plugins.index.nextStepSuppliers')"
      >
        <template #operation>
          <span class="plugin-next-step-link" @click="goToSuppliers">
            {{ $t('plugins.index.nextStepGo') }}
          </span>
        </template>
      </t-alert>
    </t-drawer>

    <!-- 支付方式展示目录：用户端收银台看到的「支付宝」「微信」 -->
    <payment-methods-drawer
      v-model:visible="paymentMethodsVisible"
      :can-manage="canManagePlugins"
      @close="paymentMethodsVisible = false"
      @saved="loadPlugins('payment')"
    />

    <!-- 支付渠道实例：同一插件配多家上游（易支付本体 / GorixPay / 自建站） -->
    <payment-channels-drawer
      v-model:visible="channelsDrawer.visible"
      :plugin-id="channelsDrawer.pluginId"
      :schema="channelsDrawer.schema"
      @close="channelsDrawer.visible = false"
      @saved="loadPlugins(channelsDrawer.domain)"
    />

    <t-dialog
      v-model:visible="testVisible"
      width="560px"
      :header="currentPlugin ? currentPlugin.name + $t('plugins.index.testSuffix') : $t('plugins.index.testTitle')"
      :cancel-btn="$t('plugins.index.close')"
    >
      <template v-if="currentPlugin">
        <div v-if="currentPlugin.domain === 'sms'" class="plugin-test-section">
          <div class="plugin-test-section__header">
            <strong>{{ $t('plugins.test.sendTestSms') }}</strong>
            <span class="plugin-test-section__hint">{{ $t('plugins.test.sendTestSmsHint') }}</span>
          </div>
          <t-space direction="vertical" style="width: 100%">
            <t-input v-model="smsTestPhone" :placeholder="$t('plugins.test.phonePlaceholder')" maxlength="20" />
            <t-button block variant="outline" :loading="smsTesting" @click="sendTestSms">{{
              $t('plugins.test.sendTestSms')
            }}</t-button>
          </t-space>
        </div>

        <div v-else-if="currentPlugin.domain === 'mail'" class="plugin-test-section">
          <div class="plugin-test-section__header">
            <strong>{{ $t('plugins.test.sendTestEmail') }}</strong>
            <span class="plugin-test-section__hint">{{ $t('plugins.test.sendTestEmailHint') }}</span>
          </div>
          <t-space direction="vertical" style="width: 100%">
            <t-input v-model="systemEmailTestTo" :placeholder="$t('plugins.test.recipientPlaceholder')" />
            <t-button block variant="outline" :loading="emailTesting" @click="openSystemEmailTest">{{
              $t('plugins.test.sendTestEmail')
            }}</t-button>
          </t-space>
        </div>

        <div v-else-if="currentPlugin.domain === 'verification'" class="plugin-test-section">
          <div class="plugin-test-section__header">
            <strong>{{ $t('plugins.test.createVerificationTask') }}</strong>
            <span class="plugin-test-section__hint">{{ $t('plugins.test.createVerificationTaskHint') }}</span>
          </div>
          <t-space direction="vertical" style="width: 100%">
            <t-input
              v-model="verificationTestForm.real_name"
              :placeholder="$t('plugins.test.testNamePlaceholder')"
              maxlength="64"
            />
            <t-input
              v-model="verificationTestForm.card_no"
              :placeholder="$t('plugins.test.testIdCardPlaceholder')"
              maxlength="32"
            />
            <t-button block variant="outline" :loading="verificationTesting" @click="runVerificationTest">{{
              $t('plugins.test.createTestTask')
            }}</t-button>
          </t-space>
          <div v-if="verificationTestResult" class="plugin-test-result">
            <div class="plugin-test-result__item">
              <span class="plugin-test-result__label">{{ $t('plugins.test.verifyLink') }}</span>
              <t-input
                :model-value="String(verificationTestResult.verify_url || '')"
                readonly
                class="plugin-test-result__value"
              />
              <t-button variant="text" @click="copyText(String(verificationTestResult.verify_url || ''))">{{
                $t('plugins.test.copy')
              }}</t-button>
            </div>
            <div v-if="verificationTestResult.task_no" class="plugin-test-result__item">
              <span class="plugin-test-result__label">{{ $t('plugins.test.taskNo') }}</span>
              <span>{{ verificationTestResult.task_no }}</span>
            </div>
          </div>
        </div>

        <div v-else-if="currentPlugin.domain === 'payment'" class="plugin-test-section">
          <div class="plugin-test-section__header">
            <strong>{{ $t('plugins.test.createPaymentOrder') }}</strong>
            <span class="plugin-test-section__hint">{{ $t('plugins.test.createPaymentOrderHint') }}</span>
          </div>
          <t-button block variant="outline" :loading="paymentTesting" @click="runPaymentTest">{{
            $t('plugins.test.createPennyTestOrder')
          }}</t-button>
          <div v-if="paymentTestResult" class="plugin-test-result">
            <div class="plugin-test-result__item">
              <span class="plugin-test-result__label">{{ $t('plugins.test.payUrl') }}</span>
              <t-input
                :model-value="String(paymentTestResult.qr_code || '')"
                readonly
                class="plugin-test-result__value"
              />
              <t-button variant="text" @click="copyText(String(paymentTestResult.qr_code || ''))">{{
                $t('plugins.test.copy')
              }}</t-button>
            </div>
            <div v-if="paymentTestResult.out_trade_no" class="plugin-test-result__item">
              <span class="plugin-test-result__label">{{ $t('plugins.test.testOrderNo') }}</span>
              <span>{{ paymentTestResult.out_trade_no }}</span>
            </div>
          </div>
        </div>

        <div v-else-if="currentPlugin.domain === 'captcha'" class="plugin-test-section">
          <div class="plugin-test-section__header">
            <strong>{{ $t('plugins.test.captchaTest') }}</strong>
            <span class="plugin-test-section__hint">{{ $t('plugins.test.captchaTestHint') }}</span>
          </div>
          <t-button block variant="outline" :loading="captchaTesting" @click="runCaptchaTest">{{
            $t('plugins.test.popupCaptchaAndTest')
          }}</t-button>
          <div v-if="captchaTestResult" class="plugin-test-result">
            <div class="plugin-test-result__item">
              <span class="plugin-test-result__label">{{ $t('plugins.test.verifyResult') }}</span>
              <t-tag :theme="captchaTestResult.verified ? 'success' : 'danger'" variant="light">
                {{ captchaTestResult.verified ? $t('plugins.test.verifyPassed') : $t('plugins.test.verifyFailed') }}
              </t-tag>
            </div>
            <div v-if="captchaTestResult.message" class="plugin-test-result__item">
              <span>{{ captchaTestResult.message }}</span>
            </div>
            <div v-if="captchaTestResult.error_type" class="plugin-test-result__item">
              <span class="plugin-test-result__label">{{ $t('plugins.test.diagnostics') }}</span>
              <span>{{ captchaTestResult.error_type }}</span>
            </div>
          </div>
        </div>

        <div v-else-if="currentPlugin.domain === 'upstream'" class="plugin-test-section">
          <div class="plugin-test-section__header">
            <strong>{{ $t('plugins.test.connectionTest') }}</strong>
            <span class="plugin-test-section__hint">{{ $t('plugins.test.connectionTestHint') }}</span>
          </div>
          <t-button block variant="outline" :loading="connectionTesting" @click="runConnectionTest">{{
            $t('plugins.test.startConnectionTest')
          }}</t-button>
          <div v-if="connectionTestResult" class="plugin-test-result">
            <div class="plugin-test-result__item">
              <span class="plugin-test-result__label">{{ $t('plugins.test.connectionStatus') }}</span>
              <t-tag :theme="connectionTestResult.healthy ? 'success' : 'danger'" variant="light">
                {{
                  connectionTestResult.healthy ? $t('plugins.test.connectionOk') : $t('plugins.test.connectionError')
                }}
              </t-tag>
            </div>
            <div v-if="connectionTestResult.capability" class="plugin-test-result__item">
              <span class="plugin-test-result__label">{{ $t('plugins.test.capability') }}</span>
              <span>{{ connectionTestResult.capability }}</span>
            </div>
            <div v-if="connectionTestResult.message" class="plugin-test-result__item">
              <span>{{ connectionTestResult.message }}</span>
            </div>
          </div>
        </div>
      </template>
    </t-dialog>

    <t-dialog
      v-model:visible="smtpAccountDialogVisible"
      :header="editingSmtpAccountIndex >= 0 ? $t('plugins.smtp.editAccount') : $t('plugins.smtp.addAccountTitle')"
      width="520px"
      :confirm-btn="{ content: $t('plugins.smtp.saveAccount'), loading: savingConfig }"
      @confirm="confirmSmtpAccount"
    >
      <!-- SMTP 账号弹窗沿用插件配置表单的字段结构，两处排版不再各一套 -->
      <div class="smtp-account-form">
        <div class="admin-field">
          <span class="admin-field__label">{{ $t('plugins.smtp.host') }}</span>
          <div class="admin-field__control">
            <t-input v-model="smtpAccountForm.host" :placeholder="$t('plugins.smtp.hostPlaceholder')" />
          </div>
        </div>
        <div class="admin-field">
          <span class="admin-field__label">{{ $t('plugins.smtp.portLabel') }}</span>
          <div class="admin-field__control admin-field__control--narrow">
            <t-input-number v-model="smtpAccountForm.port" :min="1" :max="65535" theme="column" />
          </div>
        </div>
        <div class="admin-field">
          <span class="admin-field__label">{{ $t('plugins.smtp.account') }}</span>
          <div class="admin-field__control">
            <t-input v-model="smtpAccountForm.username" :placeholder="$t('plugins.smtp.accountPlaceholder')" />
          </div>
        </div>
        <div class="admin-field">
          <span class="admin-field__label">{{ $t('plugins.smtp.password') }}</span>
          <div class="admin-field__control">
            <secret-input
              v-if="editingSmtpAccountIndex >= 0 && smtpAccountForm.password_configured"
              v-model="smtpAccountForm.password"
              :has-value="smtpAccountForm.password_configured"
              :placeholder="$t('plugins.smtp.configuredKeepBlank')"
              :reset-key="`smtp:${currentPlugin?.id || 'new'}:${smtpAccountForm.__index ?? editingSmtpAccountIndex}`"
              :can-reveal="canRevealPluginSecrets"
              :reveal="revealSmtpAccountPassword"
              @edited-change="(value: boolean) => (smtpAccountPasswordEdited = value)"
              @reveal-error="
                (error: unknown) =>
                  MessagePlugin.error(errorMessage(error, t('plugins.index.revealSmtpPasswordFailed')))
              "
            />
            <t-input
              v-else
              v-model="smtpAccountForm.password"
              type="password"
              :placeholder="
                editingSmtpAccountIndex >= 0
                  ? $t('plugins.smtp.configuredKeepBlank')
                  : $t('plugins.smtp.passwordPlaceholder')
              "
            />
          </div>
        </div>
        <div class="admin-field">
          <span class="admin-field__label">{{ $t('plugins.smtp.fromName') }}</span>
          <div class="admin-field__control">
            <t-input v-model="smtpAccountForm.from_name" :placeholder="$t('plugins.smtp.fromNamePlaceholder')" />
          </div>
        </div>
        <div class="admin-field">
          <span class="admin-field__label">{{ $t('plugins.smtp.encryption') }}</span>
          <div class="admin-field__control admin-field__control--medium">
            <t-select v-model="smtpAccountForm.encryption" clearable>
              <t-option :label="$t('plugins.smtp.encryptionAuto')" value="" />
              <t-option label="SSL" value="ssl" />
              <t-option label="TLS" value="tls" />
              <t-option :label="$t('plugins.smtp.encryptionNone')" value="none" />
            </t-select>
          </div>
        </div>
        <div class="admin-field admin-field--switch">
          <span class="admin-field__label">{{ $t('plugins.smtp.status') }}</span>
          <div class="admin-field__control">
            <t-switch v-model="smtpAccountForm.enabled" />
          </div>
        </div>
      </div>
    </t-dialog>
    <t-dialog
      v-model:visible="emailTestVisible"
      :header="$t('plugins.test.sendTestEmail')"
      width="480px"
      :confirm-btn="{ content: $t('plugins.test.send'), loading: emailTesting }"
      @confirm="sendTestEmail"
    >
      <div class="email-test-form">
        <div class="admin-field">
          <span class="admin-field__label">{{ $t('plugins.test.recipient') }}</span>
          <div class="admin-field__control">
            <t-input
              v-model="emailTestForm.to"
              :placeholder="$t('plugins.test.recipientPlaceholder')"
              :status="emailTestErrors.to ? 'error' : undefined"
              @change="clearEmailTestError('to')"
            />
          </div>
          <!-- 校验错误紧跟在控件下方，不占标签行 -->
          <p v-if="emailTestErrors.to" class="admin-field__desc email-test-form__error">{{ emailTestErrors.to }}</p>
        </div>
      </div>
    </t-dialog>
  </div>
</template>
<script setup lang="ts">
import './index.less';

import DataState from '@shared/user-v3/components/DataState.vue';
import { useMediaQuery } from '@vueuse/core';
import { BrowseIcon, BrowseOffIcon, ChevronRightIcon, MoreIcon } from 'tdesign-icons-vue-next';
import type { DropdownOption, PrimaryTableCol } from 'tdesign-vue-next';
import { DialogPlugin, MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import type {
  IntegrationPluginConfigSchema,
  IntegrationPluginDomain,
  IntegrationPluginRecord,
  IntegrationPluginTestResult,
  IntegrationPluginTestResultData,
} from '@/api/admin/plugins';
import { pluginsApi } from '@/api/admin/plugins';
import { settingsApi } from '@/api/admin/settings';
import AdminViewModeSwitch from '@/components/admin-view-mode-switch/index.vue';
import SecretInput from '@/components/secret-input/index.vue';
import { useAdminViewMode } from '@/composables/useAdminViewMode';
import { AdminPermissions } from '@/constants/permissions';
import { useGeeTestCaptcha } from '@/hooks/useGeeTestCaptcha';
import { t } from '@/locales';
import { hasAdminPermission } from '@/utils/permission';
import { errorMessage } from '@/utils/userMessage';

import PaymentChannelsDrawer from './PaymentChannelsDrawer.vue';
import PaymentMethodsDrawer from './PaymentMethodsDrawer.vue';
import PluginActions from './PluginActions.vue';
import { integrationPluginCache } from './pluginCache';

defineOptions({ name: 'AdminIntegrationPlugins' });

const router = useRouter();
function goToSuppliers() {
  showNextStepHint.value = false;
  currentPlugin.value = null;
  configVisible.value = false;
  router.push('/admin/products/suppliers');
}
const route = useRoute();

interface SmtpAccountForm {
  __index: number | null;
  host: string;
  port: number;
  username: string;
  password: string;
  from_name: string;
  encryption: string;
  enabled: boolean;
  password_configured: boolean;
}

const domainTabs: Array<{ value: IntegrationPluginDomain; label: string }> = [
  { value: 'captcha', label: t('plugins.index.categoryCaptcha') },
  { value: 'verification', label: t('plugins.index.categoryVerification') },
  { value: 'payment', label: t('plugins.index.categoryPayment') },
  { value: 'mail', label: t('plugins.index.categoryMail') },
  { value: 'sms', label: t('plugins.index.categorySms') },
  { value: 'upstream', label: t('plugins.index.categoryUpstream') },
  { value: 'addons', label: t('plugins.index.categoryAddons') },
  { value: 'social', label: t('plugins.index.categorySocial') },
];

const singleEnabledDomains = new Set<IntegrationPluginDomain>(['captcha', 'verification', 'mail', 'sms']);
const isMobile = useMediaQuery('(max-width: 768px)');
// 插件原只有卡片形态，默认取 card；列表式给需要逐行扫状态与运行记录的场景
const { mode: viewMode, setMode: setViewMode } = useAdminViewMode('admin-integration-plugins', 'card');
const activeDomain = ref<IntegrationPluginDomain>(resolveRouteDomain());
// 按插件域缓存放在模块级单例（见 pluginCache.ts）：route.fullPath 变化会重挂组件，
// 单实例缓存跨不过 tab 切换。新实例直接用已预热缓存渲染，首次整页加载才显示加载块。
const {
  lists: pluginsByDomain,
  loaded: loadedDomains,
  loading: loadingDomains,
  errors: domainErrors,
  hasLoadedAny: hasLoadedAnyDomain,
} = integrationPluginCache;
const initialLoadDone = ref<boolean>(
  integrationPluginCache.hasLoadedAny.value || Boolean(integrationPluginCache.loaded[activeDomain.value]),
);
// 当前域已加载时用该域列表；未命中缓存时暂留上一个域的列表，配合覆盖式 loading，
// 避免切换瞬间空出一整块内容区。
const plugins = computed<IntegrationPluginRecord[]>(
  () => pluginsByDomain[activeDomain.value] ?? integrationPluginCache.lastList.value,
);
// 当前域从未成功加载过时，加载失败必须显示错误态而不是上一域的列表（否则会把别的域的卡片当成当前域操作）。
const currentError = computed(() => domainErrors[activeDomain.value] ?? '');
const hasCurrentDomainData = computed(() => Boolean(loadedDomains[activeDomain.value]));
// 首屏请求慢时，切到已预热成功的域也应立即结束整块加载态；
// 只要任意域已成功加载过（hasLoadedAnyDomain），后续切到冷域也走覆盖式刷新，
// 不再回退成整块首屏加载态，避免把已显示的缓存内容整块替换掉。
const initialLoading = computed(
  () => !initialLoadDone.value && !hasLoadedAnyDomain.value && !loadedDomains[activeDomain.value],
);
const refreshing = computed(
  () => hasLoadedAnyDomain.value && Boolean(loadingDomains[activeDomain.value]) && !loadedDomains[activeDomain.value],
);
const scanning = ref(false);
const savingConfig = ref(false);
// 配置保存后展示「下一步」引导（点「去新增供应商」跳到上游提供商页）
const showNextStepHint = ref(false);
const actionLoading = ref('');
const configVisible = ref(false);
const configLoading = ref(false);
const testVisible = ref(false);
const healthCheckSequence = ref(0);
const currentPlugin = ref<IntegrationPluginRecord | null>(null);
const configForm = reactive<Record<string, any>>({});
const smtpAccountDialogVisible = ref(false);
const editingSmtpAccountIndex = ref(-1);
const smtpAccountForm = reactive<SmtpAccountForm>({
  __index: null,
  host: '',
  port: 465,
  username: '',
  password: '',
  from_name: '',
  encryption: '',
  enabled: true,
  password_configured: false,
});

const currentSchema = computed(() => currentPlugin.value?.config_schema || []);

/**
 * 列表视图列：只保留管理员扫一眼要判断的字段（是什么、哪个域、版本、状态、最近运行）。
 * 操作按钮与卡片视图共用 PluginActions，启用/停用条件不会两边分叉。
 */
const columns: PrimaryTableCol[] = [
  { colKey: 'name', title: t('plugins.index.columnPlugin'), minWidth: 220 },
  { colKey: 'domain', title: t('plugins.index.columnDomain'), width: 130 },
  { colKey: 'version', title: t('plugins.index.columnVersion'), width: 100 },
  { colKey: 'status', title: t('plugins.index.columnStatus'), width: 110 },
  { colKey: 'runtime', title: t('plugins.index.columnRuntime'), width: 160 },
  { colKey: 'actions', title: t('common.action'), fixed: 'right', width: 380 },
];

/** 可折叠分组的收起状态，键为该分组 divider 的 key */
const collapsedSections = ref<Record<string, boolean>>({});

/** 带所属分节标记的 schema 字段，分节为空表示不受折叠影响 */
type ConfigSchemaField = IntegrationPluginConfigSchema & { __section: string | null };

/**
 * 给每个字段标注所属的可折叠分组，并把 notice 型提示提到所在分节的顶部。
 *
 * 分组规则：标了 collapsible 的 divider，其后直到下一个 divider 之前的字段都归入该分组；
 * 普通 divider 会把分组归属清空。divider 自身永远可见——它就是折叠开关。
 *
 * 提示前置的原因：notice 是整段配置的补充说明（场景开关为什么强制、账号列表怎么维护），
 * 夹在两个字段中间时读起来像某一个字段的备注，也切断了相邻字段之间的对照。
 */
const visibleSchema = computed<ConfigSchemaField[]>(() => {
  const result: ConfigSchemaField[] = [];
  let sectionKey: string | null = null;
  let sectionFields: ConfigSchemaField[] = [];

  // 收齐一个分节的字段后再统一写出，notice 排在该分节最前
  const flushSection = () => {
    if (!sectionFields.length) return;
    result.push(
      ...sectionFields.filter((field) => field.type === 'notice'),
      ...sectionFields.filter((field) => field.type !== 'notice'),
    );
    sectionFields = [];
  };

  currentSchema.value
    .filter((field) => isFieldVisible(field))
    .forEach((field) => {
      if (field.type === 'divider') {
        flushSection();
        sectionKey = field.collapsible ? field.key : null;
        result.push({ ...field, __section: null });
        return;
      }

      sectionFields.push({ ...field, __section: sectionKey });
    });
  flushSection();

  return result;
});

function isSectionCollapsed(field: IntegrationPluginConfigSchema & { __section?: string | null }) {
  const section = field.__section;

  return Boolean(section) && collapsedSections.value[section as string] === true;
}

function toggleSection(key: string) {
  collapsedSections.value = {
    ...collapsedSections.value,
    [key]: !collapsedSections.value[key],
  };
}

/**
 * 按 schema 重建折叠状态。可折叠分组默认收起，除非显式声明 collapsed: false。
 *
 * 已有状态优先保留：openConfig 会先用列表里的插件数据渲染、随后再用 detail 覆盖，
 * 两次都会走到这里；不保留的话，用户在这个间隙展开的分组会被重新收起。
 * 切换到另一个插件时由调用方先清空状态。
 */
function initCollapsedSections() {
  const next: Record<string, boolean> = {};
  const current = collapsedSections.value;

  currentSchema.value.forEach((field) => {
    if (field.type === 'divider' && field.collapsible) {
      next[field.key] = field.key in current ? current[field.key] : field.collapsed !== false;
    }
  });

  collapsedSections.value = next;
}
const smtpAccounts = computed<SmtpAccountForm[]>(() => (Array.isArray(configForm.accounts) ? configForm.accounts : []));

const emailTestVisible = ref(false);
const emailTesting = ref(false);
const testingAccountIndex = ref(-1);
const emailTestForm = reactive({ to: '' });
const systemEmailTestTo = ref('');
const emailTestErrors = reactive<Record<'to', string>>({
  to: '',
});
const canManagePlugins = computed(() => hasAdminPermission(AdminPermissions.INTEGRATION_PLUGIN_MANAGE));
const canManageSettings = computed(() => hasAdminPermission(AdminPermissions.SETTINGS_MANAGE));
// 上游面板同源检测开关：设置项 system.console_module_origin_check_enabled
const originCheckEnabled = ref(true);
const originCheckSaving = ref(false);
// 面板区域首屏预热开关：设置项 system.console_area_preload_all_enabled，缺省开启
const areaPreloadAllEnabled = ref(true);
const areaPreloadAllSaving = ref(false);
// 两个开关都读 system 分组，一次请求一起取回，不必各打一遍
const panelSettingsLoading = ref(false);
const canTestPlugins = computed(() => hasAdminPermission(AdminPermissions.INTEGRATION_PLUGIN_TEST));
const canRevealPluginSecrets = computed(() => hasAdminPermission(AdminPermissions.INTEGRATION_PLUGIN_SECRET_REVEAL));
const EMAIL_PATTERN = /^[^\s@]+@[^\s@][^\s.@]*\.[^\s@]+$/;

const smsTestPhone = ref('');
const smsTesting = ref(false);
const smtpAccountPasswordEdited = ref(false);
const verificationTestForm = reactive({ real_name: '', card_no: '' });
const verificationTesting = ref(false);
const verificationTestResult = ref<IntegrationPluginTestResultData | null>(null);
const paymentTesting = ref(false);
const paymentTestResult = ref<IntegrationPluginTestResultData | null>(null);
const captchaTesting = ref(false);
const captchaTestResult = ref<IntegrationPluginTestResultData | null>(null);
const connectionTesting = ref(false);
const connectionTestResult = ref<IntegrationPluginTestResultData | null>(null);
const { verify: openCaptchaVerify } = useGeeTestCaptcha();
const MASKED_SECRET_VALUE = '********';
const visibleSecretKeys = reactive<Record<string, boolean>>({});
const loadedSecretValues = reactive<Record<string, string>>({});
const editedSecretKeys = reactive<Record<string, boolean>>({});
const loadingSecretKeys = reactive<Record<string, boolean>>({});

onMounted(() => {
  normalizeLegacyDomainLink();
  void loadPlugins().finally(() => {
    initialLoadDone.value = true;
  });
  prefetchOtherDomains();
  loadUpstreamPanelSettings();
});

function normalizeDomain(value: unknown): IntegrationPluginDomain | null {
  const domain = Array.isArray(value) ? value[0] : value;
  return domainTabs.some((item) => item.value === domain) ? (domain as IntegrationPluginDomain) : null;
}

function resolveRouteDomain(): IntegrationPluginDomain {
  // 每个插件域都有独立路径（/admin/integration-plugins/<domain>），路径是唯一真源；
  // 旧版 tab 生成的链接可能同时带路径与 ?domain=（如 /admin/integration-plugins/captcha?domain=mail），
  // 旧版行为是 query 优先；这里保持同一优先级，随后 normalizeLegacyDomainLink() 会把地址规范化为独立路径。
  return normalizeDomain(route.query.domain) || normalizeDomain(route.meta.pluginDomain) || 'captcha';
}

/**
 * 把旧版带 ?domain= 的链接规范化到独立路径（并去掉 domain 查询参数）。
 * 例如 /admin/integration-plugins/captcha?domain=mail → /admin/integration-plugins/mail。
 */
function normalizeLegacyDomainLink() {
  if (route.query.domain === undefined) return;
  const query = { ...route.query };
  delete query.domain;
  void router.replace({ path: `/admin/integration-plugins/${resolveRouteDomain()}`, query });
}

/**
 * 切插件域：切到该域自己的路由路径（/admin/integration-plugins/<domain>）。
 *
 * 不再往当前 URL 上追加 ?domain=，每个域都是可分享、可回退的独立 location；
 * 侧栏高亮由 permission.ts 的 altPaths 别名表把各域路径映射回「插件」入口。
 * 真正的数据加载交给下面的 route watcher，不在两处各拉一次接口。
 */
function handleDomainChange(value: unknown) {
  const nextDomain = normalizeDomain(value);
  if (!nextDomain || nextDomain === activeDomain.value) return;

  const query = { ...route.query };
  delete query.domain;
  void router.replace({ path: `/admin/integration-plugins/${nextDomain}`, query });
}

watch(
  () => [route.path, route.query.domain, route.meta.pluginDomain],
  () => {
    const nextDomain = resolveRouteDomain();
    normalizeLegacyDomainLink();
    if (nextDomain === activeDomain.value) return;
    activeDomain.value = nextDomain;
    // plugins 是跨实例缓存的计算属性：命中缓存立即切到目标域；未命中先保留上一域列表。
    void loadPlugins(nextDomain);
    loadUpstreamPanelSettings();
  },
);

watch(testVisible, (visible) => {
  if (!visible) {
    resetTestResults();
  }
});

function applyPlugins(domain: IntegrationPluginDomain, list: IntegrationPluginRecord[]) {
  pluginsByDomain[domain] = list;
  loadedDomains[domain] = true;
  delete domainErrors[domain];
  hasLoadedAnyDomain.value = true;
  if (activeDomain.value === domain) integrationPluginCache.lastList.value = list;
}

/**
 * 加载某一插件域的列表。
 *
 * 结果按域写入缓存，并按域记录请求序号：同一域连续触发刷新时，只有最新一次
 * 请求的结果会落地，避免慢的旧响应覆盖新数据。切换 tab 时命中缓存立即渲染，
 * 加载态只在「该域从未加载过」时出现，不会清空整块内容区。
 */
async function loadPlugins(domain: IntegrationPluginDomain = activeDomain.value) {
  const seq = (integrationPluginCache.requestSeq[domain] ?? 0) + 1;
  integrationPluginCache.requestSeq[domain] = seq;
  loadingDomains[domain] = true;
  delete domainErrors[domain];
  try {
    const response = await pluginsApi.list({ domain });
    if (integrationPluginCache.requestSeq[domain] !== seq) return;
    applyPlugins(domain, response.list || []);
  } catch (error) {
    if (integrationPluginCache.requestSeq[domain] !== seq) return;
    const message = errorMessage(error, t('plugins.index.loadListFailed'));
    domainErrors[domain] = message;
    if (activeDomain.value === domain) {
      MessagePlugin.error(message);
    }
  } finally {
    if (integrationPluginCache.requestSeq[domain] === seq) loadingDomains[domain] = false;
  }
}

/** 错误态的重试入口：只重取当前域，成功后清掉该域的错误标记。 */
function retryLoadPlugins() {
  void loadPlugins(activeDomain.value);
}

/** 首屏加载完成后后台预热其余插件域，保证之后切换 tab 全部命中缓存、无加载闪烁。 */
function prefetchOtherDomains() {
  const current = activeDomain.value;
  domainTabs.forEach((item) => {
    if (item.value === current || loadedDomains[item.value] || loadingDomains[item.value]) return;
    void loadPlugins(item.value);
  });
}

/**
 * 「上游」域的两个面板开关一次取回：都在 system 分组里，
 * 分开请求会把同一个分组重复打一遍。
 */
async function loadUpstreamPanelSettings() {
  if (activeDomain.value !== 'upstream') return;

  panelSettingsLoading.value = true;
  try {
    const response = await settingsApi.list({ group: 'system', page_size: 100 });
    const list = response.list || [];
    // 空值等同「未配置」：返回 null 表示不覆盖，保持各自的默认值
    const read = (key: string): boolean | null => {
      const item = list.find((entry) => entry.key === key);
      const raw = item ? item.value : null;

      return raw === null || raw === '' ? null : isTruthySetting(raw);
    };

    const originCheck = read('console_module_origin_check_enabled');
    if (originCheck !== null) originCheckEnabled.value = originCheck;

    const preloadAll = read('console_area_preload_all_enabled');
    if (preloadAll !== null) areaPreloadAllEnabled.value = preloadAll;
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('plugins.index.loadUpstreamSettingsFailed')));
  } finally {
    panelSettingsLoading.value = false;
  }
}

function isTruthySetting(value: unknown): boolean {
  return [true, 1, '1', 'true', 'on'].includes(value as string | number | boolean);
}

async function saveOriginCheck(value: string | number | boolean) {
  if (!canManageSettings.value) {
    MessagePlugin.warning(t('plugins.index.noSettingsPermission'));
    originCheckEnabled.value = !value;
    return;
  }

  originCheckSaving.value = true;
  try {
    await settingsApi.save({
      group: 'system',
      settings: { console_module_origin_check_enabled: value ? 1 : 0 },
    });
    MessagePlugin.success(value ? t('plugins.index.originCheckEnabled') : t('plugins.index.originCheckDisabled'));
  } catch (error) {
    originCheckEnabled.value = !value;
    MessagePlugin.error(errorMessage(error, t('plugins.index.saveOriginCheckFailed')));
  } finally {
    originCheckSaving.value = false;
  }
}

async function saveAreaPreloadAll(value: string | number | boolean) {
  if (!canManageSettings.value) {
    MessagePlugin.warning(t('plugins.index.noSettingsPermission'));
    areaPreloadAllEnabled.value = !value;
    return;
  }

  areaPreloadAllSaving.value = true;
  try {
    await settingsApi.save({
      group: 'system',
      settings: { console_area_preload_all_enabled: value ? 1 : 0 },
    });
    MessagePlugin.success(value ? t('plugins.index.panelPreloadEnabled') : t('plugins.index.panelPreloadDisabled'));
  } catch (error) {
    areaPreloadAllEnabled.value = !value;
    MessagePlugin.error(errorMessage(error, t('plugins.index.savePanelPreloadFailed')));
  } finally {
    areaPreloadAllSaving.value = false;
  }
}

async function scanPlugins() {
  if (!canManagePlugins.value) {
    MessagePlugin.warning(t('plugins.index.noManagePermission'));
    return;
  }

  // 扫描期间用户可能切到别的域：固定发起时的域，响应写回该域缓存，避免污染当前域。
  const domain = activeDomain.value;
  scanning.value = true;
  try {
    const response = await pluginsApi.scan({ domain });
    applyPlugins(domain, response.list || []);
    MessagePlugin.success(t('plugins.index.scanDone'));
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('plugins.index.scanFailed')));
  } finally {
    scanning.value = false;
  }
}

async function installPlugin(plugin: IntegrationPluginRecord) {
  if (!canManagePlugins.value) return;

  await runAction(plugin, 'install', async () => {
    const installed = await pluginsApi.install({ domain: plugin.domain, slug: plugin.slug });
    MessagePlugin.success(t('plugins.index.installSuccess'));
    await loadPlugins(installed.domain || plugin.domain);
    if (installed.id) openConfig(installed);
  });
}

async function enablePlugin(plugin: IntegrationPluginRecord) {
  if (!canManagePlugins.value) return;
  if (!plugin.id) return;
  const disabledReason = enableDisabledReason(plugin);
  if (disabledReason) {
    MessagePlugin.warning(disabledReason);
    return;
  }

  await runAction(plugin, 'enable', async () => {
    await pluginsApi.enable(plugin.id as string | number);
    MessagePlugin.success(t('plugins.index.enabledSuccess'));
    await loadPlugins(plugin.domain);
  });
}

async function disablePlugin(plugin: IntegrationPluginRecord) {
  if (!canManagePlugins.value) return;
  if (!plugin.id) return;
  await runAction(plugin, 'disable', async () => {
    await pluginsApi.disable(plugin.id as string | number);
    MessagePlugin.success(t('plugins.index.disabledSuccess'));
    await loadPlugins(plugin.domain);
  });
}

const BINDING_TABLE_LABELS: Record<string, string> = {
  get integration_plugin_bindings() {
    return t('plugins.index.bindingPlugin');
  },
  get supplier_plugin_bindings() {
    return t('plugins.index.bindingSupplier');
  },
  get product_upstream_bindings() {
    return t('plugins.index.bindingProduct');
  },
  get service_upstream_bindings() {
    return t('plugins.index.bindingService');
  },
};

function bindingSummary(plugin: IntegrationPluginRecord): string {
  return Object.entries(plugin.binding_counts || {})
    .filter(([, count]) => Number(count) > 0)
    .map(([table, count]) => t('plugins.index.bindingCount', { label: BINDING_TABLE_LABELS[table] || table, count }))
    .join('、');
}

function deletePlugin(plugin: IntegrationPluginRecord) {
  if (!canManagePlugins.value) return;
  if (!plugin.id) return;

  // 插件仍被业务绑定引用时，卸载会硬删这些绑定且无法恢复，必须让管理员看到影响范围再确认。
  const summary = bindingSummary(plugin);
  const force = Number(plugin.business_reference_count || 0) > 0 || summary !== '';

  const dialog = DialogPlugin.confirm({
    header: force ? t('plugins.index.forceUninstallTitle') : t('plugins.index.deleteTitle'),
    body: force
      ? t('plugins.index.forceUninstallReferenced', {
          name: plugin.name,
          summary: summary ? t('plugins.index.uninstallReferencedSummary', { summary }) : '',
        })
      : t('plugins.index.deleteConfirm', { name: plugin.name }),
    confirmBtn: {
      content: force ? t('plugins.index.forceUninstall') : t('plugins.index.confirmDelete'),
      theme: 'danger',
    },
    async onConfirm() {
      dialog.destroy();
      await runAction(plugin, 'delete', async () => {
        await pluginsApi.remove(plugin.id as string | number, force);
        MessagePlugin.success(t('plugins.index.deleteSuccess'));
        await loadPlugins(plugin.domain);
        if (currentPlugin.value?.id === plugin.id) configVisible.value = false;
      });
    },
  });
}

async function healthCheck(plugin: IntegrationPluginRecord) {
  if (!canTestPlugins.value) return;
  if (!plugin.id) return;
  const sequence = ++healthCheckSequence.value;
  await runAction(plugin, 'health', async () => {
    const result = await pluginsApi.healthCheck(plugin.id as string | number);
    if (sequence !== healthCheckSequence.value) return;
    const healthy = result.detail?.result?.healthy !== false;
    if (!healthy) {
      MessagePlugin.error(String(result.message || t('plugins.index.healthCheckFailed')));
      await openTest(plugin, sequence);
      return;
    }

    MessagePlugin.success(String(result.message || t('plugins.index.healthCheckOk')));
    if (supportsSystemTest(plugin.domain)) {
      await openTest(plugin, sequence);
    }
  });
}

function supportsSystemTest(domain: IntegrationPluginDomain) {
  return ['mail', 'sms', 'verification', 'payment', 'captcha', 'upstream'].includes(domain);
}

async function openConfig(plugin: IntegrationPluginRecord) {
  if (!plugin.id) return;

  currentPlugin.value = plugin;
  // 切换插件时先清空折叠状态，避免沿用上一个插件的展开情况
  collapsedSections.value = {};
  fillConfigForm(plugin);
  initCollapsedSections();
  resetTestResults();
  configLoading.value = true;
  configVisible.value = true;

  try {
    const detail = await pluginsApi.detail(plugin.id);
    currentPlugin.value = detail;
    fillConfigForm(detail);
    initCollapsedSections();
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('plugins.index.loadConfigFailed')));
  } finally {
    configLoading.value = false;
  }
}

async function openTest(plugin: IntegrationPluginRecord, sequence?: number) {
  if (!plugin.id) return;
  try {
    const detail = await pluginsApi.detail(plugin.id);
    if (sequence !== undefined && sequence !== healthCheckSequence.value) return;
    if (String(detail.id ?? '') !== String(plugin.id)) return;
    currentPlugin.value = detail;
    resetTestResults();
    testVisible.value = true;
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('plugins.index.loadTestFailed')));
  }
}

function resetTestResults() {
  verificationTestResult.value = null;
  paymentTestResult.value = null;
  captchaTestResult.value = null;
  connectionTestResult.value = null;
  verificationTestForm.real_name = '';
  verificationTestForm.card_no = '';
  smsTestPhone.value = '';
  systemEmailTestTo.value = '';
}

async function openSystemEmailTest() {
  const to = systemEmailTestTo.value.trim();
  if (!to || !EMAIL_PATTERN.test(to)) {
    MessagePlugin.error(t('plugins.test.recipientInvalid'));
    return;
  }

  if (!currentPlugin.value?.id) return;

  emailTesting.value = true;
  try {
    await pluginsApi.testEmail(currentPlugin.value.id, {
      account_index: 0,
      to,
    });
    MessagePlugin.success(t('plugins.test.testEmailSuccess'));
    systemEmailTestTo.value = '';
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('plugins.index.testEmailFailed')));
  } finally {
    emailTesting.value = false;
  }
}

async function saveConfig() {
  if (!canManagePlugins.value) {
    MessagePlugin.warning(t('plugins.index.noManagePermission'));
    return;
  }

  if (configLoading.value) {
    return;
  }

  if (!currentPlugin.value?.id) return;
  // 保存期间用户可能切走：刷新目标固定为被保存插件所属的域，不跟随当前活动域。
  const pluginDomain = currentPlugin.value.domain ?? activeDomain.value;
  savingConfig.value = true;
  try {
    const payload = buildConfigPayload();
    const detail = await pluginsApi.updateConfig(currentPlugin.value.id, payload);
    currentPlugin.value = detail;
    fillConfigForm(detail);
    MessagePlugin.success(t('plugins.index.saveConfigSuccess'));
    // 上游插件配置保存后，下一步是到「上游提供商」建供应商；这里给一条直达引导，
    // 免得管理员在「插件页 → 供应商页」之间自己找路（走查报告：流程跨 3 页 4 个断点）。
    showNextStepHint.value = true;
    await loadPlugins(detail.domain || pluginDomain);
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('plugins.index.saveConfigFailed')));
  } finally {
    savingConfig.value = false;
  }
}

async function runAction(plugin: IntegrationPluginRecord, action: string, callback: () => Promise<void>) {
  actionLoading.value = actionKey(plugin, action);
  try {
    await callback();
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('plugins.index.operationFailed')));
  } finally {
    actionLoading.value = '';
  }
}

function fillConfigForm(plugin: IntegrationPluginRecord) {
  Object.keys(configForm).forEach((key) => delete configForm[key]);
  resetSecretState();
  const config = plugin.config || {};
  (plugin.config_schema || []).forEach((field) => {
    if (isDisplayOnlyField(field) && field.type !== 'readonly') {
      return;
    }

    if (isSmtpAccountsField(field)) {
      configForm[field.key] = smtpAccountPreview(field, plugin).map((account) => ({
        ...account,
        password: '',
      }));
      return;
    }

    if (fieldHasSecretValue(field, plugin)) {
      configForm[field.key] = '';
      return;
    }

    const value = config[field.key] ?? field.default ?? field.value ?? defaultFieldValue(field);
    if (field.type === 'json') {
      configForm[field.key] = typeof value === 'string' ? value : JSON.stringify(value || [], null, 2);
    } else if (field.type === 'multi_select' || field.type === 'checkbox') {
      configForm[field.key] = Array.isArray(value) ? value : [];
    } else if (field.type === 'switch') {
      configForm[field.key] = Boolean(value);
    } else {
      configForm[field.key] = value;
    }
  });
}

function buildConfigPayload() {
  const payload: Record<string, unknown> = {};
  currentSchema.value.forEach((field) => {
    if (isDisplayOnlyField(field)) {
      return;
    }

    const value = configForm[field.key];
    if (isSmtpAccountsField(field)) {
      payload[field.key] = smtpAccounts.value.map((account) => ({
        __index: account.__index,
        host: account.host,
        port: Number(account.port || 0),
        username: account.username,
        password: account.password,
        from_name: account.from_name,
        encryption: account.encryption,
        enabled: account.enabled !== false,
      }));
      return;
    }

    if (fieldHasSecretValue(field)) {
      if (!editedSecretKeys[field.key] || isBlankSecretValue(value)) return;
    }

    if (field.type === 'json') {
      payload[field.key] = parseJsonField(value, fieldLabel(field));
    } else {
      payload[field.key] = value;
    }
  });
  return payload;
}

function parseJsonField(value: unknown, label: string) {
  if (Array.isArray(value) || (value && typeof value === 'object')) return value;
  const raw = String(value || '').trim();
  if (!raw) return [];
  try {
    return JSON.parse(raw);
  } catch {
    throw new Error(t('plugins.index.jsonInvalid', { label }));
  }
}

function fieldLabel(field: IntegrationPluginConfigSchema) {
  return field.label || field.title || field.key;
}

/**
 * schema 文本是纯文本，后端为强调写了 markdown 加粗标记。
 * 这里直接当纯文本渲染，去掉 ** 才不会在界面上原样露出。
 */
function plainText(value: unknown) {
  return String(value ?? '')
    .replace(/\*\*/g, '')
    .trim();
}

/** 字段说明：这个参数是什么、填什么格式、留空会怎样；没有就整行不渲染 */
function fieldDescription(field: IntegrationPluginConfigSchema) {
  return plainText(field.description);
}

/** 开关只有 44px 宽：标签与开关同行、说明独占下一行，省纵向空间 */
function fieldWrapperClass(field: IntegrationPluginConfigSchema) {
  return field.type === 'switch' ? 'admin-field admin-field--switch' : 'admin-field';
}

/**
 * 控件宽度按字段类型决定，不再看 schema 里的 width（现有插件一个都没声明，等于靠猜）：
 * 数字、单选、勾选这类短值收窄；下拉与单行文本 320px；URL、密钥、多行、账号列表铺满整行。
 * 同一列里的控件长度统一，长说明也不会把控件挤成半截。
 */
function fieldControlClass(field: IntegrationPluginConfigSchema) {
  if (field.secret || field.type === 'password') return '';
  if (field.type === 'number' || field.type === 'radio' || field.type === 'checkbox') {
    return 'admin-field__control--narrow';
  }
  if (['text', 'email', 'phone', 'select', 'multi_select'].includes(field.type || '')) {
    return 'admin-field__control--medium';
  }
  return '';
}

function fieldPlaceholder(field: IntegrationPluginConfigSchema) {
  if (field.placeholder) return field.placeholder;
  if (fieldHasSecretValue(field)) return t('plugins.smtp.configuredKeepBlank');
  if (field.type === 'json') return t('plugins.index.jsonPlaceholder');
  // 没有自带示例值就留空：placeholder 里再写一遍「请输入 XX」只是重复旁边的标签
  return '';
}

function inputType(field: IntegrationPluginConfigSchema) {
  if (field.secret || field.type === 'password') return 'password';
  if (field.type === 'url') return 'url';
  if (field.type === 'phone') return 'tel';
  return 'text';
}

function isSecretInputField(field: IntegrationPluginConfigSchema) {
  return !isSmtpAccountsField(field) && Boolean(field.secret || field.type === 'password');
}

function isSecretTextareaField(field: IntegrationPluginConfigSchema) {
  return !isSmtpAccountsField(field) && Boolean(field.secret) && (field.type === 'textarea' || field.type === 'json');
}

function secretInputDisplayValue(field: IntegrationPluginConfigSchema) {
  if (!fieldHasSecretValue(field)) return configForm[field.key] ?? '';
  if (isSecretVisible(field)) return configForm[field.key] ?? loadedSecretValues[field.key] ?? '';
  if (editedSecretKeys[field.key]) return configForm[field.key] ?? '';
  return MASKED_SECRET_VALUE;
}

function secretInputType(field: IntegrationPluginConfigSchema) {
  if (fieldHasSecretValue(field) && !isSecretVisible(field) && !editedSecretKeys[field.key]) return 'text';
  if (fieldHasSecretValue(field) && isSecretVisible(field)) return 'text';
  return inputType(field);
}

function handleSecretFocus(field: IntegrationPluginConfigSchema) {
  if (!fieldHasSecretValue(field) || isSecretVisible(field) || editedSecretKeys[field.key]) return;
  configForm[field.key] = '';
  editedSecretKeys[field.key] = true;
}

function handleSecretInput(field: IntegrationPluginConfigSchema, value: string) {
  if (
    fieldHasSecretValue(field) &&
    !isSecretVisible(field) &&
    !editedSecretKeys[field.key] &&
    value === MASKED_SECRET_VALUE
  ) {
    return;
  }

  configForm[field.key] = value;
  if (fieldHasSecretValue(field)) {
    editedSecretKeys[field.key] = true;
  }
}

function isSecretVisible(field: IntegrationPluginConfigSchema) {
  return Boolean(visibleSecretKeys[field.key]);
}

async function toggleSecretVisibility(field: IntegrationPluginConfigSchema) {
  if (!canRevealPluginSecrets.value) return;
  if (!currentPlugin.value?.id || loadingSecretKeys[field.key]) return;

  if (isSecretVisible(field)) {
    visibleSecretKeys[field.key] = false;
    editedSecretKeys[field.key] = false;
    return;
  }

  if (loadedSecretValues[field.key] !== undefined) {
    configForm[field.key] = loadedSecretValues[field.key];
    visibleSecretKeys[field.key] = true;
    editedSecretKeys[field.key] = false;
    return;
  }

  loadingSecretKeys[field.key] = true;
  try {
    const response = await pluginsApi.revealSecret(currentPlugin.value.id, field.key);
    const value = response.value;
    loadedSecretValues[field.key] = typeof value === 'string' ? value : JSON.stringify(value ?? '');
    configForm[field.key] = loadedSecretValues[field.key];
    visibleSecretKeys[field.key] = true;
    editedSecretKeys[field.key] = false;
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('plugins.index.revealSecretFailed')));
  } finally {
    loadingSecretKeys[field.key] = false;
  }
}

async function revealPluginSecret(field: IntegrationPluginConfigSchema) {
  if (!canRevealPluginSecrets.value) return '';
  if (!currentPlugin.value?.id) return '';
  const response = await pluginsApi.revealSecret(currentPlugin.value.id, field.key);
  return response.value;
}

function resetSecretState() {
  [visibleSecretKeys, loadedSecretValues, editedSecretKeys, loadingSecretKeys].forEach((store) => {
    Object.keys(store).forEach((key) => delete store[key]);
  });
}

function textareaMinRows(field: IntegrationPluginConfigSchema) {
  if (field.rows && field.rows > 0) return field.rows;
  return field.type === 'json' ? 6 : 4;
}

function readonlyValue(field: IntegrationPluginConfigSchema) {
  const value = configForm[field.key] ?? field.value ?? field.default ?? '';
  if (Array.isArray(value) || (value && typeof value === 'object')) return JSON.stringify(value);
  return String(value);
}

function noticeTheme(field: IntegrationPluginConfigSchema) {
  if (field.theme === 'success' || field.theme === 'warning' || field.theme === 'error') return field.theme;
  return 'info';
}

function isDisplayOnlyField(field: IntegrationPluginConfigSchema) {
  return field.type === 'notice' || field.type === 'divider' || field.type === 'readonly';
}

function defaultFieldValue(field: IntegrationPluginConfigSchema): boolean | unknown[] | string {
  if (field.type === 'switch') return false;
  if (field.type === 'multi_select' || field.type === 'checkbox') return [];
  return '';
}

function isFieldVisible(field: IntegrationPluginConfigSchema) {
  if (field.visible === false) return false;
  const condition = field.visible_when;
  if (!condition?.field) return true;

  const currentValue = configForm[condition.field];
  const expectedValue = condition.value;
  if (condition.operator === 'neq') return currentValue !== expectedValue;
  if (condition.operator === 'in') return Array.isArray(expectedValue) && expectedValue.includes(currentValue);
  if (condition.operator === 'not_in') return Array.isArray(expectedValue) && !expectedValue.includes(currentValue);
  return currentValue === expectedValue;
}

function fieldHasSecretValue(field: IntegrationPluginConfigSchema, plugin = currentPlugin.value) {
  return Boolean(field.secret && plugin?.has_secret_values?.[field.key]);
}

function isBlankSecretValue(value: unknown) {
  if (value === null || value === undefined) return true;
  if (typeof value === 'string') return value.trim() === '';
  return false;
}

function isSmtpAccountsField(field: IntegrationPluginConfigSchema) {
  return field.key === 'accounts' && field.secret && field.type === 'json';
}

function smtpAccountPreview(field: IntegrationPluginConfigSchema, plugin = currentPlugin.value): SmtpAccountForm[] {
  const preview = plugin?.secret_previews?.[field.key];
  if (!preview || preview.type !== 'smtp_accounts' || !Array.isArray(preview.items)) return [];

  return preview.items.map((item) => ({
    __index: Number.isFinite(Number(item.index)) ? Number(item.index) : null,
    host: String(item.host || ''),
    username: String(item.username || ''),
    port: Number(item.port || 465),
    encryption: String(item.encryption || ''),
    from_name: String(item.from_name || ''),
    enabled: item.enabled !== false,
    password: '',
    password_configured: Boolean(item.password_configured),
  }));
}

function smtpAccountActionOptions(account: SmtpAccountForm) {
  const actions = [];
  if (canManagePlugins.value) {
    actions.push({
      content: account.enabled === false ? t('plugins.index.enableAccount') : t('plugins.index.pauseAccount'),
      value: 'toggle',
    });
    actions.push({ content: t('plugins.index.edit'), value: 'edit' });
  }
  if (canTestPlugins.value) {
    actions.push({ content: t('plugins.test.sendTestEmail'), value: 'test' });
  }
  if (canManagePlugins.value) {
    actions.push({ content: t('plugins.index.delete'), value: 'delete' });
  }
  return actions;
}

function handleSmtpAccountActionHandler(index: number) {
  return (data: DropdownOption) => handleSmtpAccountAction(String(data.value), index);
}

async function handleSmtpAccountAction(action: string, index: number) {
  if (action === 'edit') {
    openSmtpAccountDialog(index);
    return;
  }

  if (action === 'test') {
    if (!canTestPlugins.value) return;
    testingAccountIndex.value = index;
    emailTestForm.to = '';
    clearEmailTestErrors();
    emailTestVisible.value = true;
    return;
  }

  if (action === 'toggle') {
    if (!canManagePlugins.value) return;
    const account = smtpAccounts.value[index];
    if (!account) return;
    account.enabled = account.enabled === false;
    await saveConfig();
    return;
  }

  if (action === 'delete') {
    if (!canManagePlugins.value) return;
    const dialog = DialogPlugin.confirm({
      header: t('plugins.index.deleteAccountTitle'),
      body: t('plugins.index.deleteAccountConfirm'),
      confirmBtn: { content: t('plugins.index.confirmDelete'), theme: 'danger' },
      async onConfirm() {
        dialog.destroy();
        smtpAccounts.value.splice(index, 1);
        await saveConfig();
      },
    });
  }
}

function openSmtpAccountDialog(index = -1) {
  if (!canManagePlugins.value) return;

  editingSmtpAccountIndex.value = index;
  smtpAccountPasswordEdited.value = false;
  const account = index >= 0 ? smtpAccounts.value[index] : null;
  Object.assign(smtpAccountForm, {
    __index: account?.__index ?? null,
    host: account?.host ?? '',
    port: Number(account?.port || 465),
    username: account?.username ?? '',
    password: '',
    from_name: account?.from_name ?? '',
    encryption: account?.encryption ?? '',
    enabled: account?.enabled !== false,
    password_configured: Boolean(account?.password_configured),
  });
  smtpAccountDialogVisible.value = true;
}

async function confirmSmtpAccount() {
  if (!canManagePlugins.value) return;

  if (smtpAccountForm.host.trim() === '' || smtpAccountForm.username.trim() === '') {
    MessagePlugin.error(t('plugins.test.smtpHostAccountRequired'));
    return;
  }

  if (editingSmtpAccountIndex.value < 0 && smtpAccountForm.password.trim() === '') {
    MessagePlugin.error(t('plugins.test.smtpPasswordRequired'));
    return;
  }

  const payload = {
    __index: smtpAccountForm.__index,
    host: smtpAccountForm.host.trim(),
    port: Number(smtpAccountForm.port || 465),
    username: smtpAccountForm.username.trim(),
    password: editingSmtpAccountIndex.value >= 0 && !smtpAccountPasswordEdited.value ? '' : smtpAccountForm.password,
    from_name: smtpAccountForm.from_name.trim(),
    encryption: smtpAccountForm.encryption,
    enabled: smtpAccountForm.enabled,
    password_configured: smtpAccountForm.password.trim() !== '' || smtpAccountForm.password_configured,
  };

  if (editingSmtpAccountIndex.value >= 0) {
    smtpAccounts.value.splice(editingSmtpAccountIndex.value, 1, payload);
  } else {
    smtpAccounts.value.push(payload);
  }

  smtpAccountDialogVisible.value = false;
  await saveConfig();
}

async function revealSmtpAccountPassword() {
  if (!canRevealPluginSecrets.value) return '';
  if (!currentPlugin.value?.id) return '';
  const response = await pluginsApi.revealSecret(currentPlugin.value.id, 'accounts');
  const accounts = Array.isArray(response.value) ? response.value : [];
  const index = smtpAccountForm.__index ?? editingSmtpAccountIndex.value;
  const account = accounts[Number(index)];
  return account && typeof account === 'object' ? String((account as Record<string, unknown>).password || '') : '';
}

async function sendTestEmail() {
  if (!canTestPlugins.value) return;

  clearEmailTestErrors();

  const to = emailTestForm.to.trim();

  if (!to) {
    emailTestErrors.to = t('plugins.index.recipientRequired');
    return;
  }

  if (!EMAIL_PATTERN.test(to)) {
    emailTestErrors.to = t('plugins.index.recipientInvalid');
    return;
  }

  if (!currentPlugin.value?.id) return;

  emailTesting.value = true;
  try {
    await pluginsApi.testEmail(currentPlugin.value.id, {
      account_index: testingAccountIndex.value,
      to,
    });
    MessagePlugin.success(t('plugins.test.testEmailSuccess'));
    emailTestVisible.value = false;
  } catch (error) {
    const fieldErrors = extractFieldErrors(error);
    if (fieldErrors.to) {
      Object.assign(emailTestErrors, fieldErrors);
    }
    MessagePlugin.error(errorMessage(error, t('plugins.index.testEmailFailed')));
  } finally {
    emailTesting.value = false;
  }
}

function clearEmailTestError(field: keyof typeof emailTestErrors) {
  emailTestErrors[field] = '';
}

function clearEmailTestErrors() {
  Object.keys(emailTestErrors).forEach((field) => {
    emailTestErrors[field as keyof typeof emailTestErrors] = '';
  });
}

interface FieldErrorPayload {
  response?: { data?: { data?: { errors?: Record<string, string[]> } } };
}

function extractFieldErrors(error: unknown) {
  const errors = (error as FieldErrorPayload)?.response?.data?.data?.errors;
  return {
    to: firstError(errors?.to),
  };
}

function firstError(messages: unknown): string {
  if (Array.isArray(messages)) return String(messages[0] || '');
  return '';
}

async function sendTestSms() {
  if (!canTestPlugins.value) return;

  const phone = smsTestPhone.value.trim();
  if (!phone) {
    MessagePlugin.error(t('plugins.test.phoneRequired'));
    return;
  }
  if (!currentPlugin.value?.id) return;

  smsTesting.value = true;
  try {
    await pluginsApi.testSms(currentPlugin.value.id, { phone });
    MessagePlugin.success(t('plugins.test.testSmsSuccess'));
    smsTestPhone.value = '';
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('plugins.index.testSmsFailed')));
  } finally {
    smsTesting.value = false;
  }
}

function readTestResult(response: IntegrationPluginTestResult) {
  const raw = response?.detail?.result;
  if (!raw) return null;

  const data = raw.data && typeof raw.data === 'object' ? raw.data : {};
  const source = { ...data, ...raw };
  const rawData = source.raw && typeof source.raw === 'object' ? source.raw : {};
  const certifyId = String(source.certify_id || '');
  const taskNo = String(source.task_no || rawData.task_no || certifyId || '');

  return {
    ...source,
    message: String(source.message || data.message || response.message || ''),
    task_no: taskNo || undefined,
    verify_url: String(source.verify_url || rawData.verify_url || '') || undefined,
  } as IntegrationPluginTestResultData;
}

async function runVerificationTest() {
  if (!canTestPlugins.value) return;

  const realName = verificationTestForm.real_name.trim();
  const cardNo = verificationTestForm.card_no.trim();
  if (!realName || !cardNo) {
    MessagePlugin.error(t('plugins.test.testNameIdRequired'));
    return;
  }
  if (!currentPlugin.value?.id) return;

  verificationTesting.value = true;
  verificationTestResult.value = null;
  try {
    const response = await pluginsApi.testVerification(currentPlugin.value.id, {
      real_name: realName,
      card_no: cardNo,
    });
    const result = readTestResult(response);
    verificationTestResult.value = result;
    if (result?.success) {
      MessagePlugin.success(result.message || t('plugins.index.testTaskCreated'));
      verificationTestForm.card_no = '';
    } else {
      MessagePlugin.error(result?.message || t('plugins.index.testTaskCreateFailed'));
    }
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('plugins.index.createTestTaskFailed')));
  } finally {
    verificationTesting.value = false;
  }
}

async function runPaymentTest() {
  if (!canTestPlugins.value) return;
  if (!currentPlugin.value?.id) return;

  paymentTesting.value = true;
  paymentTestResult.value = null;
  try {
    const response = await pluginsApi.testPayment(currentPlugin.value.id);
    const result = readTestResult(response);
    paymentTestResult.value = result;
    if (result?.success) {
      MessagePlugin.success(result.message || t('plugins.index.testPaymentCreated'));
    } else {
      MessagePlugin.error(result?.message || t('plugins.index.testPaymentCreateFailed'));
    }
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('plugins.index.createTestPaymentFailed')));
  } finally {
    paymentTesting.value = false;
  }
}

async function runCaptchaTest() {
  if (!canTestPlugins.value) return;
  if (!currentPlugin.value?.id) return;

  captchaTesting.value = true;
  captchaTestResult.value = null;
  try {
    const captcha = (await openCaptchaVerify()) as Record<string, unknown> | null;
    if (!captcha) {
      MessagePlugin.error(t('plugins.test.verifyResultMissing'));
      return;
    }

    const response = await pluginsApi.testCaptcha(currentPlugin.value.id, {
      lot_number: String(captcha.lot_number || ''),
      captcha_output: String(captcha.captcha_output || ''),
      pass_token: String(captcha.pass_token || ''),
      gen_time: String(captcha.gen_time || ''),
    });
    const result = readTestResult(response);
    captchaTestResult.value = result;
    if (result?.success) {
      MessagePlugin.success(result.message || t('plugins.test.verifyPassed'));
    } else {
      MessagePlugin.error(result?.message || t('plugins.index.verifyNotPassed'));
    }
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('plugins.index.verifyTestFailed')));
  } finally {
    captchaTesting.value = false;
  }
}

async function runConnectionTest() {
  if (!canTestPlugins.value) return;
  if (!currentPlugin.value?.id) return;

  connectionTesting.value = true;
  connectionTestResult.value = null;
  try {
    const response = await pluginsApi.testConnection(currentPlugin.value.id);
    const result = readTestResult(response);
    connectionTestResult.value = result;
    if (result?.success) {
      MessagePlugin.success(result.message || t('plugins.test.connectionOk'));
    } else {
      MessagePlugin.error(result?.message || t('plugins.index.connectionTestFailed'));
    }
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('plugins.index.connectionTestFailed')));
  } finally {
    connectionTesting.value = false;
  }
}

async function copyText(value: string) {
  if (!value) return;
  try {
    await navigator.clipboard.writeText(value);
    MessagePlugin.success(t('common.copied'));
  } catch {
    MessagePlugin.error(t('common.copyFailedManual'));
  }
}

function fieldOptions(field: IntegrationPluginConfigSchema) {
  const options = field.options;
  if (Array.isArray(options)) {
    return options.map((item) => ({
      label: String(item.label ?? item.value ?? ''),
      value: item.value ?? item.label ?? '',
    }));
  }
  return Object.entries(options || {}).map(([value, label]) => ({ label: String(label), value }));
}

function domainLabel(domain: string) {
  return domainTabs.find((item) => item.value === domain)?.label || domain;
}

function enableDisabledReason(plugin: IntegrationPluginRecord) {
  const apiReason = typeof plugin.enable_disabled_reason === 'string' ? plugin.enable_disabled_reason.trim() : '';
  if (apiReason) return apiReason;
  if (plugin.is_enabled || !singleEnabledDomains.has(plugin.domain)) return '';

  const currentPluginId = String(plugin.id ?? '');
  const enabledPlugin = plugins.value.find(
    (item) => item.domain === plugin.domain && item.is_enabled && String(item.id ?? '') !== currentPluginId,
  );
  if (!enabledPlugin) return '';

  return t('plugins.index.featureConflict', { name: enabledPlugin.name });
}

function pluginStatusText(plugin: IntegrationPluginRecord) {
  if (plugin.is_enabled) return t('plugins.index.pluginEnabled');
  if (plugin.is_installed) return t('plugins.index.pluginInstalled');
  return t('plugins.index.pluginNotInstalled');
}

function latestRuntimeText(plugin: IntegrationPluginRecord) {
  const log = plugin.latest_runtime_log;
  if (!log) return t('plugins.index.runtimeNone');
  const status = String(log.status || '').toLowerCase();
  const statusText =
    status === 'failed'
      ? t('plugins.index.statusFailed')
      : status === 'success'
        ? t('plugins.index.statusSuccess')
        : status || t('plugins.index.statusUnknown');
  return t('plugins.index.runtimeStatus', { status: statusText });
}

function runtimeStatusTheme(plugin: IntegrationPluginRecord) {
  const status = String(plugin.latest_runtime_log?.status || '').toLowerCase();
  if (status === 'failed') return 'danger';
  if (status === 'success') return 'success';
  return 'default';
}

/** 支付方式展示目录抽屉：用户端收银台文案与图标 */
const paymentMethodsVisible = ref(false);

/** 支付渠道实例抽屉：同一插件多套上游配置 */
const channelsDrawer = reactive({
  visible: false,
  pluginId: null as number | string | null,
  schema: [] as IntegrationPluginConfigSchema[],
  domain: 'payment' as IntegrationPluginDomain,
});

function openChannels(plugin: IntegrationPluginRecord) {
  channelsDrawer.pluginId = plugin.id ?? null;
  channelsDrawer.schema = plugin.config_schema ?? [];
  channelsDrawer.domain = plugin.domain;
  channelsDrawer.visible = true;
}

function openRuntimeLogs(plugin: IntegrationPluginRecord) {
  if (!plugin.id) return;
  router.push({
    path: '/admin/logs/runtime',
    query: {
      plugin_id: String(plugin.id),
    },
  });
}

function actionKey(plugin: IntegrationPluginRecord, action: string) {
  return `${plugin.domain}:${plugin.slug}:${action}`;
}
</script>
