<template>
  <div class="website-layout">
    <a class="skip-to-content" href="#main-content">{{
      $t("layout.a11y.skipToMainContent")
    }}</a>
    <header
      ref="headerRef"
      class="site-header"
      :class="{ scrolled: headerScrolled, 'is-overlay': headerOverlay }"
      @focusin="keepMegaMenu()"
      @focusout="handleHeaderFocusOut"
    >
      <div class="container header-bar">
        <router-link to="/" class="logo" :aria-label="appStore.siteName">
          <img
            v-if="logoSrc"
            :src="logoSrc"
            :alt="appStore.siteName"
            class="logo-image"
            @error="handleLogoError"
          />
          <!-- 品牌配置未解析前用骨架占位：此前是空白 span，顶部会先空一块再出现 logo -->
          <SkeletonBlock
            v-else-if="!appStore.brandingResolved"
            class="logo-skeleton"
            :width="148"
            :height="32"
            :radius="3"
          />
          <span v-else-if="logoLoadFailed" class="logo-fallback">{{
            appStore.siteName
          }}</span>
        </router-link>

        <nav
          class="main-nav"
          @mouseleave="scheduleCloseMegaMenu()"
          :aria-label="$t('layout.a11y.mainNavigation')"
        >
          <router-link
            v-for="item in navigationItems"
            :key="item.to"
            :to="item.to"
            custom
            v-slot="{ href, navigate }"
          >
            <a
              :href="href"
              class="main-nav__link"
              :class="{ 'is-active': isNavActive(item) }"
              :aria-expanded="
                item.menuId ? activeMenuId === item.menuId : undefined
              "
              :aria-haspopup="item.menuId ? 'true' : undefined"
              @mouseenter="handleNavHover(item)"
              @focus="handleNavFocus(item)"
              @click="onNavItemClick(item, $event, navigate)"
            >
              <span>{{ item.label }}</span>
              <el-icon v-if="item.menuId" class="main-nav__arrow"
                ><ArrowDown
              /></el-icon>
            </a>
          </router-link>
        </nav>

        <transition name="mega-menu">
          <div
            v-if="activeMenuId"
            class="mega-menu"
            @mouseenter="keepMegaMenu()"
            @mouseleave="scheduleCloseMegaMenu()"
          >
            <div class="mega-menu__inner container">
              <template v-if="activeMenuId === 'products'">
                <div class="mega-menu__types">
                  <span class="mega-menu__col-title">{{
                    $t("layout.nav.productCatalog")
                  }}</span>
                  <router-link
                    v-for="type in navProductTypes"
                    :key="type.value"
                    :to="resolveTypePath(type)"
                    class="mega-type-btn"
                    :class="{ active: navActiveTypeValue === type.value }"
                    @mouseenter="navActivateType(type.value)"
                  >
                    <span class="mega-type-btn__label">{{ type.label }}</span>
                    <span class="mega-type-btn__count">{{
                      type.product_count
                    }}</span>
                  </router-link>
                  <MegaMenuSkeleton
                    v-if="!navProductTypes.length && navLoading"
                    variant="row"
                    :count="4"
                  />
                  <div
                    v-else-if="!navProductTypes.length"
                    class="mega-menu__col-empty"
                  >
                    {{ $t("layout.nav.noProductCatalog") }}
                  </div>
                  <!-- 点击顶栏「产品」只开关本面板，一级入口统一放这里，
                       与公告/帮助面板的「查看全部」保持同一种模式。 -->
                  <router-link to="/products" class="mega-type-more">{{
                    $t("layout.nav.viewAllProducts")
                  }}</router-link>
                </div>
                <div class="mega-menu__groups" :aria-busy="navGroupsPending">
                  <span class="mega-menu__col-title">
                    {{ $t("product.group.level1") }} ·
                    {{ navActiveTypeLabel || $t("layout.nav.all") }}
                  </span>
                  <!-- 取数中先占位：既不闪「暂无产品分类」，也不会让面板高度塌下去 -->
                  <MegaMenuSkeleton
                    v-if="navGroupsPending && !navActiveGroups.length"
                    :count="navActiveGroupCount"
                  />
                  <div
                    v-else-if="navGroupsError && !navActiveGroups.length"
                    class="mega-menu__empty"
                  >
                    <p class="mega-menu__empty-text">
                      {{ $t("layout.notice.categoryLoadFailed") }}
                    </p>
                    <button
                      type="button"
                      class="mega-menu__retry"
                      @click="navReloadGroups"
                    >
                      {{ $t("layout.product.reload") }}
                    </button>
                  </div>
                  <template v-else>
                    <router-link
                      v-for="group in navActiveGroups"
                      :key="group.id"
                      :to="resolveGroupPath(group)"
                      class="mega-group-card"
                    >
                      <span class="mega-group-card__name">{{
                        group.name
                      }}</span>
                      <span class="mega-group-card__desc">{{
                        group.slogan ||
                        $t("layout.product.productCount", {
                          count: group.product_count,
                        })
                      }}</span>
                    </router-link>
                    <div
                      v-if="!navActiveGroups.length"
                      class="mega-menu__empty"
                    >
                      {{ $t("layout.product.emptyCategories") }}
                    </div>
                  </template>
                </div>
              </template>

              <template v-else-if="activeMenuId === 'notices'">
                <div class="mega-menu__types">
                  <span class="mega-menu__col-title">{{
                    $t("layout.notice.categoryTitle")
                  }}</span>
                  <button
                    type="button"
                    class="mega-type-btn"
                    :class="{ active: !navNoticesActiveCategory }"
                    @mouseenter="navNoticesActivateCategory(null)"
                  >
                    <span class="mega-type-btn__label">{{
                      $t("layout.notice.allAnnouncements")
                    }}</span>
                    <span class="mega-type-btn__count">{{
                      navNoticesItems.length
                    }}</span>
                  </button>
                  <button
                    v-for="cat in navNoticesCategories"
                    :key="cat.label"
                    type="button"
                    class="mega-type-btn"
                    :class="{ active: navNoticesActiveCategory === cat.label }"
                    @mouseenter="navNoticesActivateCategory(cat.label)"
                  >
                    <span class="mega-type-btn__label">{{ cat.label }}</span>
                    <span class="mega-type-btn__count">{{ cat.count }}</span>
                  </button>
                  <MegaMenuSkeleton
                    v-if="navNoticesLoading && !navNoticesItems.length"
                    variant="row"
                    :count="3"
                  />
                  <router-link to="/notices" class="mega-type-more">{{
                    $t("layout.notice.viewAll")
                  }}</router-link>
                </div>
                <div class="mega-menu__groups" :aria-busy="navNoticesLoading">
                  <MegaMenuSkeleton
                    v-if="navNoticesLoading && !navNoticesFiltered.length"
                    :count="6"
                  />
                  <div
                    v-else-if="navNoticesError && !navNoticesFiltered.length"
                    class="mega-menu__empty"
                  >
                    <p class="mega-menu__empty-text">
                      {{ $t("layout.notice.loadFailed") }}
                    </p>
                    <button
                      type="button"
                      class="mega-menu__retry"
                      @click="navReloadNotices"
                    >
                      {{ $t("layout.product.reload") }}
                    </button>
                  </div>
                  <template v-else>
                    <router-link
                      v-for="item in navNoticesFiltered"
                      :key="item.id"
                      :to="`/notices/${item.id}`"
                      class="mega-group-card"
                    >
                      <span class="mega-group-card__name">{{
                        item.title
                      }}</span>
                      <span class="mega-group-card__desc">{{
                        item.summary || formatDate(item.publish_at)
                      }}</span>
                    </router-link>
                    <div
                      v-if="!navNoticesFiltered.length"
                      class="mega-menu__empty"
                    >
                      {{ $t("layout.notice.empty") }}
                    </div>
                  </template>
                </div>
              </template>

              <template v-else-if="activeMenuId === 'help'">
                <div class="mega-menu__types">
                  <span class="mega-menu__col-title">{{
                    $t("layout.doc.categoryTitle")
                  }}</span>
                  <button
                    type="button"
                    class="mega-type-btn"
                    :class="{ active: !navHelpActiveCategory }"
                    @mouseenter="navHelpActivateCategory(null)"
                  >
                    <span class="mega-type-btn__label">{{
                      $t("layout.doc.allDocs")
                    }}</span>
                    <span class="mega-type-btn__count">{{
                      navHelpItems.length
                    }}</span>
                  </button>
                  <button
                    v-for="cat in navHelpCategories"
                    :key="cat.label"
                    type="button"
                    class="mega-type-btn"
                    :class="{ active: navHelpActiveCategory === cat.label }"
                    @mouseenter="navHelpActivateCategory(cat.label)"
                  >
                    <span class="mega-type-btn__label">{{ cat.label }}</span>
                    <span class="mega-type-btn__count">{{ cat.count }}</span>
                  </button>
                  <MegaMenuSkeleton
                    v-if="navHelpLoading && !navHelpItems.length"
                    variant="row"
                    :count="3"
                  />
                  <router-link to="/help" class="mega-type-more">{{
                    $t("layout.doc.viewAll")
                  }}</router-link>
                </div>
                <div class="mega-menu__groups" :aria-busy="navHelpLoading">
                  <MegaMenuSkeleton
                    v-if="navHelpLoading && !navHelpFiltered.length"
                    :count="6"
                  />
                  <div
                    v-else-if="navHelpError && !navHelpFiltered.length"
                    class="mega-menu__empty"
                  >
                    <p class="mega-menu__empty-text">
                      {{ $t("layout.doc.loadFailed") }}
                    </p>
                    <button
                      type="button"
                      class="mega-menu__retry"
                      @click="navReloadHelp"
                    >
                      {{ $t("layout.product.reload") }}
                    </button>
                  </div>
                  <template v-else>
                    <router-link
                      v-for="item in navHelpFiltered"
                      :key="item.id"
                      :to="`/help/${item.id}`"
                      class="mega-group-card"
                    >
                      <span class="mega-group-card__name">{{
                        item.title
                      }}</span>
                      <span class="mega-group-card__desc">{{
                        item.summary || $t("layout.nav.viewDetail")
                      }}</span>
                    </router-link>
                    <div
                      v-if="!navHelpFiltered.length"
                      class="mega-menu__empty"
                    >
                      {{ $t("layout.doc.empty") }}
                    </div>
                  </template>
                </div>
              </template>

              <template v-else-if="activeMenuId === 'solutions'">
                <div class="mega-menu__types">
                  <span class="mega-menu__col-title">{{
                    $t("layout.nav.solutions")
                  }}</span>
                  <div class="mega-type-desc">
                    {{ $t("home.solutions.subtitle") }}
                  </div>
                </div>
                <div class="mega-menu__groups">
                  <router-link
                    v-for="item in navSolutionItems"
                    :key="item.key"
                    :to="`/solutions/${item.key}`"
                    class="mega-group-card"
                  >
                    <span class="mega-group-card__name">{{ item.title }}</span>
                    <span class="mega-group-card__desc">{{ item.label }}</span>
                  </router-link>
                </div>
              </template>

              <template v-else-if="activeMenuId === 'about'">
                <div class="mega-menu__types">
                  <span class="mega-menu__col-title">{{
                    $t("layout.nav.moreLinks")
                  }}</span>
                  <div class="mega-type-desc">
                    {{ $t("layout.nav.moreLinksDesc") }}
                  </div>
                </div>
                <div class="mega-menu__groups">
                  <template v-for="link in aboutQuickLinks" :key="link.to">
                    <a
                      v-if="isConsolePath(link.to)"
                      :href="consoleUrl(link.to)"
                      class="mega-group-card"
                    >
                      <span class="mega-group-card__name">{{
                        link.title
                      }}</span>
                      <span class="mega-group-card__desc">{{ link.desc }}</span>
                    </a>
                    <router-link v-else :to="link.to" class="mega-group-card">
                      <span class="mega-group-card__name">{{
                        link.title
                      }}</span>
                      <span class="mega-group-card__desc">{{ link.desc }}</span>
                    </router-link>
                  </template>
                </div>
              </template>
            </div>
          </div>
        </transition>

        <div
          class="header-actions"
          :aria-busy="userInfoPending ? 'true' : undefined"
        >
          <el-dropdown
            class="header-lang"
            trigger="click"
            popper-class="header-lang__popper"
            @command="handleLocaleCommand"
          >
            <button
              type="button"
              class="header-lang__trigger"
              :aria-busy="localeSwitching ? 'true' : undefined"
              :aria-label="`${$t('layout.a11y.languageSwitch')}：${activeLanguageLabel}`"
            >
              <svg
                class="header-lang__globe"
                :class="{ 'header-lang__globe--switching': localeSwitching }"
                viewBox="0 0 16 16"
                width="15"
                height="15"
                fill="none"
                aria-hidden="true"
              >
                <circle
                  cx="8"
                  cy="8"
                  r="6.4"
                  stroke="currentColor"
                  stroke-width="1.3"
                />
                <path
                  d="M1.6 8h12.8M8 1.6c-4.8 4-4.8 8.8 0 12.8M8 1.6c4.8 4 4.8 8.8 0 12.8"
                  stroke="currentColor"
                  stroke-width="1.3"
                />
              </svg>
              <span class="header-lang__current">{{
                activeLanguageLabel
              }}</span>
            </button>
            <template #dropdown>
              <el-dropdown-menu>
                <el-dropdown-item
                  v-for="item in languageList"
                  :key="item.value"
                  :command="item.value"
                  :class="{ 'is-active': locale === item.value }"
                >
                  {{ item.content }}
                </el-dropdown-item>
              </el-dropdown-menu>
            </template>
          </el-dropdown>
          <!-- 登录态恢复（有 token，/user/info 还在飞）时先用等尺寸骨架占位，
               避免先闪出「登录 / 免费注册」再跳成用户名 -->
          <div
            v-if="userInfoPending"
            class="header-user-pending"
            aria-hidden="true"
          >
            <SkeletonBlock :width="34" :height="34" circle />
            <SkeletonBlock :width="76" :height="14" radius="999" />
          </div>
          <div
            v-else-if="userStore.isLoggedIn"
            ref="userMenuTriggerRef"
            class="user-menu"
          >
            <button
              type="button"
              class="header-user-trigger"
              :class="{ 'is-active': userMenuOpen }"
              :aria-label="$t('layout.user.menuLabel')"
              :aria-expanded="userMenuOpen"
              @click="toggleUserMenu"
            >
              <img
                v-if="userAvatarUrl && !userAvatarLoadFailed"
                :src="userAvatarUrl"
                class="user-avatar-img"
                alt=""
                referrerpolicy="no-referrer"
                @error="userAvatarLoadFailed = true"
              />
              <span v-else class="user-avatar-initial">{{
                userAvatarInitial
              }}</span>
              <span class="header-user-name">{{ userDisplayName }}</span>
              <el-icon class="header-user-arrow"><ArrowDown /></el-icon>
            </button>
            <transition name="user-menu-fade">
              <div v-if="userMenuOpen" class="user-menu-panel" role="menu">
                <button
                  type="button"
                  role="menuitem"
                  class="user-menu-item"
                  @click="onUserMenuCommand(consoleUrl('/client/dashboard'))"
                >
                  <el-icon><Monitor /></el-icon>{{ $t("layout.user.console") }}
                </button>
                <button
                  type="button"
                  role="menuitem"
                  class="user-menu-item"
                  @click="onUserMenuCommand(consoleUrl('/client/services'))"
                >
                  <el-icon><Box /></el-icon>{{ $t("layout.user.myServices") }}
                </button>
                <div class="user-menu-divider"></div>
                <button
                  type="button"
                  role="menuitem"
                  class="user-menu-item"
                  @click="onUserMenuCommand(consoleUrl('/client/profile'))"
                >
                  <el-icon><User /></el-icon>{{ $t("layout.user.profile") }}
                </button>
                <button
                  type="button"
                  role="menuitem"
                  class="user-menu-item"
                  @click="onUserMenuCommand(consoleUrl('/client/recharge'))"
                >
                  <el-icon><Wallet /></el-icon>{{ $t("layout.user.recharge") }}
                </button>
                <div class="user-menu-divider"></div>
                <button
                  type="button"
                  role="menuitem"
                  class="user-menu-item is-danger"
                  @click="onUserMenuCommand('logout')"
                >
                  <el-icon><CircleClose /></el-icon
                  >{{ $t("layout.user.signOut") }}
                </button>
              </div>
            </transition>
          </div>
          <template v-else>
            <a :href="consoleUrl('/client/login')" class="header-link">{{
              $t("layout.user.signIn")
            }}</a>
            <a :href="consoleUrl('/client/register')" class="header-register">{{
              $t("layout.user.registerFree")
            }}</a>
          </template>
        </div>

        <div v-if="userInfoPending" class="mobile-user-menu" aria-hidden="true">
          <span class="mobile-user-pending">
            <SkeletonBlock :width="36" :height="36" circle />
          </span>
        </div>
        <div
          v-else-if="userStore.isLoggedIn"
          ref="mobileUserMenuTriggerRef"
          class="mobile-user-menu"
        >
          <button
            type="button"
            class="mobile-user-icon is-avatar"
            :aria-label="$t('layout.user.menuLabel')"
            :aria-expanded="mobileUserMenuOpen"
            @click="toggleMobileUserMenu"
          >
            <img
              v-if="userAvatarUrl && !userAvatarLoadFailed"
              :src="userAvatarUrl"
              class="user-avatar-img"
              alt=""
              referrerpolicy="no-referrer"
              @error="userAvatarLoadFailed = true"
            />
            <span v-else class="user-avatar-initial">{{
              userAvatarInitial
            }}</span>
          </button>
          <transition name="user-menu-fade">
            <div v-if="mobileUserMenuOpen" class="user-menu-panel" role="menu">
              <button
                type="button"
                role="menuitem"
                class="user-menu-item"
                @click="onUserMenuCommand(consoleUrl('/client/dashboard'))"
              >
                <el-icon><Monitor /></el-icon>{{ $t("layout.user.console") }}
              </button>
              <button
                type="button"
                role="menuitem"
                class="user-menu-item"
                @click="onUserMenuCommand(consoleUrl('/client/services'))"
              >
                <el-icon><Box /></el-icon>{{ $t("layout.user.myServices") }}
              </button>
              <div class="user-menu-divider"></div>
              <button
                type="button"
                role="menuitem"
                class="user-menu-item"
                @click="onUserMenuCommand(consoleUrl('/client/profile'))"
              >
                <el-icon><User /></el-icon>{{ $t("layout.user.profile") }}
              </button>
              <button
                type="button"
                role="menuitem"
                class="user-menu-item"
                @click="onUserMenuCommand(consoleUrl('/client/recharge'))"
              >
                <el-icon><Wallet /></el-icon>{{ $t("layout.user.recharge") }}
              </button>
              <div class="user-menu-divider"></div>
              <button
                type="button"
                role="menuitem"
                class="user-menu-item is-danger"
                @click="onUserMenuCommand('logout')"
              >
                <el-icon><CircleClose /></el-icon
                >{{ $t("layout.user.signOut") }}
              </button>
            </div>
          </transition>
        </div>
        <a
          v-else
          :href="consoleUrl('/client/login')"
          class="mobile-user-icon"
          :aria-label="$t('layout.user.accountLogin')"
        >
          <el-icon :size="20"><User /></el-icon>
        </a>
        <button
          type="button"
          class="mobile-menu-toggle"
          :class="{ 'is-open': mobileNavVisible }"
          :aria-label="
            mobileNavVisible
              ? $t('layout.mobileMenu.close')
              : $t('layout.mobileMenu.open')
          "
          @click="mobileNavVisible = !mobileNavVisible"
        >
          <span class="hamburger">
            <span class="hamburger-line" />
            <span class="hamburger-line" />
            <span class="hamburger-line" />
          </span>
        </button>
      </div>
    </header>

    <transition name="mobile-menu-mask">
      <div
        v-if="isMobile && mobileNavVisible"
        class="mobile-menu-mask"
        @click="mobileNavVisible = false"
      />
    </transition>

    <transition name="mobile-menu-panel">
      <div v-if="isMobile && mobileNavVisible" class="mobile-menu-panel">
        <div class="mobile-menu-two-col">
          <div class="mobile-menu-col mobile-menu-col--left">
            <template
              v-for="item in navigationItems"
              :key="`mobile-${item.to}`"
            >
              <button
                v-if="item.menuId"
                type="button"
                class="mobile-first-level-item"
                :class="{ active: mobileActiveFirstLevel === item.menuId }"
                @click="mobileActiveFirstLevel = item.menuId"
              >
                <span class="mobile-first-level-label">{{ item.label }}</span>
              </button>
            </template>
            <div class="mobile-left-bottom">
              <template v-if="userStore.isLoggedIn">
                <a
                  :href="consoleUrl('/client/dashboard')"
                  class="mobile-left-login-btn"
                  >{{ $t("layout.user.console") }}</a
                >
              </template>

              <template v-else>
                <a
                  :href="consoleUrl('/client/login')"
                  class="mobile-left-login-btn"
                  >{{ $t("layout.user.signInOrRegister") }}</a
                >
              </template>
              <div class="mobile-lang-row">
                <select
                  class="mobile-lang-select"
                  :value="locale"
                  :disabled="localeSwitching"
                  aria-label="Language"
                  @change="handleLocaleCommand(String($event.target.value))"
                >
                  <option
                    v-for="item in languageList"
                    :key="'m-lang-' + item.value"
                    :value="item.value"
                  >
                    {{ item.content }}
                  </option>
                </select>
              </div>
            </div>
          </div>

          <div class="mobile-menu-col mobile-menu-col--right">
            <template v-if="mobileActiveFirstLevel === 'products'">
              <template v-if="navProductTypes.length">
                <div
                  v-for="type in navProductTypes"
                  :key="`m-type-${type.value}`"
                  class="mobile-second-group"
                >
                  <button
                    type="button"
                    class="mobile-second-level-item"
                    :class="{ active: mobileExpandedType === type.value }"
                    @click="
                      mobileExpandedType =
                        mobileExpandedType === type.value ? '' : type.value;
                      navLoadGroupsForType(type.value);
                    "
                  >
                    <span class="mobile-second-level-label">{{
                      type.label
                    }}</span>
                    <span class="mobile-second-level-right">
                      <svg
                        class="mobile-second-level-arrow"
                        :class="{ expanded: mobileExpandedType === type.value }"
                        viewBox="0 0 10 6"
                        fill="none"
                        width="10"
                        height="6"
                        aria-hidden="true"
                      >
                        <path
                          d="M1 1l4 4 4-4"
                          stroke="currentColor"
                          stroke-width="1.5"
                          stroke-linecap="round"
                          stroke-linejoin="round"
                        />
                      </svg>
                    </span>
                  </button>
                  <div
                    v-if="
                      mobileExpandedType === type.value &&
                      navGetGroupsForType(type.value).length
                    "
                    class="mobile-third-level-list"
                  >
                    <router-link
                      :to="resolveTypePath(type)"
                      class="mobile-third-level-item mobile-third-level-item--all"
                      @click="closeMobileMenu()"
                    >
                      {{ $t("layout.nav.viewAllProducts") }}
                    </router-link>
                    <router-link
                      v-for="group in navGetGroupsForType(type.value)"
                      :key="`m-group-${group.id}`"
                      :to="resolveGroupPath(group)"
                      class="mobile-third-level-item"
                      @click="closeMobileMenu()"
                    >
                      {{ group.name }}
                    </router-link>
                  </div>
                  <!-- 目录已展开、二/三级分组还在飞：用与条目同高的骨架占位 -->
                  <div
                    v-else-if="
                      mobileExpandedType === type.value && navGroupsPending
                    "
                    class="mobile-third-level-list mobile-third-level-list--skeleton"
                    aria-hidden="true"
                  >
                    <div
                      v-for="index in mobileGroupSkeletonCount(type)"
                      :key="`m-group-skeleton-${type.value}-${index}`"
                      class="mobile-menu-skeleton__sub-row"
                    >
                      <SkeletonBlock
                        :width="`${56 + ((index * 9) % 26)}%`"
                        :height="12"
                        radius="999"
                      />
                    </div>
                  </div>
                </div>
              </template>
              <div
                v-else-if="navLoading"
                class="mobile-menu-skeleton"
                aria-hidden="true"
              >
                <div
                  v-for="index in 5"
                  :key="`m-product-skeleton-${index}`"
                  class="mobile-menu-skeleton__row"
                >
                  <SkeletonBlock
                    :width="`${54 + ((index * 7) % 28)}%`"
                    :height="14"
                    radius="999"
                  />
                  <SkeletonBlock :width="18" :height="8" radius="999" />
                </div>
              </div>
              <div v-else class="mobile-menu-empty">
                {{ $t("layout.product.emptyCategories") }}
              </div>
            </template>

            <template v-else-if="mobileActiveFirstLevel === 'solutions'">
              <div class="mobile-second-group">
                <div class="mobile-solutions-head">
                  <span class="mobile-second-level-label">{{
                    $t("layout.nav.solutions")
                  }}</span>
                  <span class="mobile-solutions-desc">{{
                    $t("home.solutions.subtitle")
                  }}</span>
                </div>
                <router-link
                  v-for="item in navSolutionItems"
                  :key="`m-sol-${item.key}`"
                  :to="`/solutions/${item.key}`"
                  class="mobile-third-level-item"
                  @click="closeMobileMenu()"
                >
                  {{ item.title }}
                </router-link>
              </div>
            </template>

            <template v-else-if="mobileActiveFirstLevel === 'notices'">
              <template v-if="navNoticesCategories.length">
                <div
                  v-for="cat in navNoticesCategories"
                  :key="`m-ncat-${cat.label}`"
                  class="mobile-second-group"
                >
                  <button
                    type="button"
                    class="mobile-second-level-item"
                    :class="{ active: navNoticesActiveCategory === cat.label }"
                    @click="navNoticesActivateCategory(cat.label)"
                  >
                    <span class="mobile-second-level-label">{{
                      cat.label
                    }}</span>
                    <span class="mobile-second-level-right">
                      <svg
                        class="mobile-second-level-arrow"
                        :class="{
                          expanded: navNoticesActiveCategory === cat.label,
                        }"
                        viewBox="0 0 10 6"
                        fill="none"
                        width="10"
                        height="6"
                        aria-hidden="true"
                      >
                        <path
                          d="M1 1l4 4 4-4"
                          stroke="currentColor"
                          stroke-width="1.5"
                          stroke-linecap="round"
                          stroke-linejoin="round"
                        />
                      </svg>
                    </span>
                  </button>
                  <div
                    v-if="
                      navNoticesActiveCategory === cat.label &&
                      navNoticesFiltered.length
                    "
                    class="mobile-third-level-list"
                  >
                    <router-link
                      v-for="item in navNoticesFiltered"
                      :key="`m-ni-${item.id}`"
                      :to="`/notices/${item.id}`"
                      class="mobile-third-level-item"
                      @click="closeMobileMenu()"
                    >
                      {{ item.title }}
                    </router-link>
                  </div>
                </div>
                <router-link
                  to="/notices"
                  class="mobile-view-all"
                  @click="closeMobileMenu()"
                  >{{ $t("layout.notice.viewAllMore") }}</router-link
                >
              </template>
              <div
                v-else-if="navNoticesLoading"
                class="mobile-menu-skeleton"
                aria-hidden="true"
              >
                <div
                  v-for="index in 4"
                  :key="`m-notice-skeleton-${index}`"
                  class="mobile-menu-skeleton__row"
                >
                  <SkeletonBlock
                    :width="`${50 + ((index * 8) % 30)}%`"
                    :height="14"
                    radius="999"
                  />
                  <SkeletonBlock :width="18" :height="8" radius="999" />
                </div>
              </div>
              <div v-else class="mobile-menu-empty">
                {{ $t("layout.notice.empty") }}
              </div>
            </template>

            <template v-else-if="mobileActiveFirstLevel === 'help'">
              <template v-if="navHelpCategories.length">
                <div
                  v-for="cat in navHelpCategories"
                  :key="`m-hcat-${cat.label}`"
                  class="mobile-second-group"
                >
                  <button
                    type="button"
                    class="mobile-second-level-item"
                    :class="{ active: navHelpActiveCategory === cat.label }"
                    @click="navHelpActivateCategory(cat.label)"
                  >
                    <span class="mobile-second-level-label">{{
                      cat.label
                    }}</span>
                    <span class="mobile-second-level-right">
                      <svg
                        class="mobile-second-level-arrow"
                        :class="{
                          expanded: navHelpActiveCategory === cat.label,
                        }"
                        viewBox="0 0 10 6"
                        fill="none"
                        width="10"
                        height="6"
                        aria-hidden="true"
                      >
                        <path
                          d="M1 1l4 4 4-4"
                          stroke="currentColor"
                          stroke-width="1.5"
                          stroke-linecap="round"
                          stroke-linejoin="round"
                        />
                      </svg>
                    </span>
                  </button>
                  <div
                    v-if="
                      navHelpActiveCategory === cat.label &&
                      navHelpFiltered.length
                    "
                    class="mobile-third-level-list"
                  >
                    <router-link
                      v-for="item in navHelpFiltered"
                      :key="`m-hi-${item.id}`"
                      :to="`/help/${item.id}`"
                      class="mobile-third-level-item"
                      @click="closeMobileMenu()"
                    >
                      {{ item.title }}
                    </router-link>
                  </div>
                </div>
                <router-link
                  to="/help"
                  class="mobile-view-all"
                  @click="closeMobileMenu()"
                  >{{ $t("layout.doc.viewAllMore") }}</router-link
                >
              </template>
              <div
                v-else-if="navHelpLoading"
                class="mobile-menu-skeleton"
                aria-hidden="true"
              >
                <div
                  v-for="index in 4"
                  :key="`m-help-skeleton-${index}`"
                  class="mobile-menu-skeleton__row"
                >
                  <SkeletonBlock
                    :width="`${56 + ((index * 6) % 26)}%`"
                    :height="14"
                    radius="999"
                  />
                  <SkeletonBlock :width="18" :height="8" radius="999" />
                </div>
              </div>
              <div v-else class="mobile-menu-empty">
                {{ $t("layout.doc.empty") }}
              </div>
            </template>

            <template v-else-if="mobileActiveFirstLevel === 'about'">
              <template
                v-for="link in aboutQuickLinks"
                :key="`m-about-${link.to}`"
              >
                <a
                  v-if="isConsolePath(link.to)"
                  :href="consoleUrl(link.to)"
                  class="mobile-third-level-item mobile-third-level-item--link"
                >
                  {{ link.title }}
                </a>
                <router-link
                  v-else
                  :to="link.to"
                  class="mobile-third-level-item mobile-third-level-item--link"
                  @click="closeMobileMenu()"
                >
                  {{ link.title }}
                </router-link>
              </template>
            </template>
          </div>
        </div>
      </div>
    </transition>

    <main id="main-content" class="site-main">
      <router-view v-slot="{ Component }">
        <!--
          这里曾经套了一层 <transition name="page-fade" mode="out-in">，但 .page-fade-*
          的样式从未定义过（等于没有动效），反而在「独立配置页 → 返回选购页」时
          把视图卡在离场态：路由已经切回分类页，<main> 里却一直只有一个注释节点，
          页面整块空白，必须刷新才恢复。去掉过渡后返回立即渲染；
          将来要做页面切换动效，先在 CSS 里定义好 page-fade 类再加回来。
        -->
        <component :is="Component" v-if="Component" />
        <!-- 页面 chunk 尚未解析时用与目标页同形的骨架兜住内容区，不留白 -->
        <RouteLoadingFallback v-else />
      </router-view>
    </main>

    <footer v-if="!hideFooter" class="site-footer">
      <div class="container">
        <div class="footer-top">
          <div class="footer-brand">
            <div class="footer-logo">
              <img
                v-if="logoSrc"
                :src="logoSrc"
                :alt="appStore.siteName"
                class="footer-logo-image"
                @error="handleFooterLogoError"
              />
              <SkeletonBlock
                v-else-if="!appStore.brandingResolved"
                :width="148"
                :height="40"
                :radius="3"
              />
              <span
                v-else-if="footerLogoLoadFailed"
                class="footer-logo-fallback"
                >{{ appStore.siteName }}</span
              >
            </div>
            <p class="footer-brand__desc">
              {{ $t("layout.footer.brandDesc") }}
            </p>
            <!-- 站点配置未返回前，联系方式先用与真实值等高的骨架占位，
                 避免先显示「待补充群号」再跳成真实号码 -->
            <ul
              v-if="!appStore.brandingResolved"
              class="footer-contact"
              aria-hidden="true"
            >
              <li
                v-for="labelKey in footerContactLabelKeys"
                :key="`footer-contact-pending-${labelKey}`"
              >
                <span class="footer-contact__label">{{ $t(labelKey) }}</span>
                <SkeletonBlock :width="120" :height="13" radius="999" />
              </li>
            </ul>
            <ul v-else class="footer-contact">
              <li v-for="item in supportContacts" :key="item.key">
                <span class="footer-contact__label">{{ item.label }}</span>
                <a
                  v-if="item.key === 'qq-group' && appStore.supportGroupLink"
                  :href="appStore.supportGroupLink"
                  class="footer-contact__value footer-contact__link"
                  target="_blank"
                  rel="noopener noreferrer"
                  >{{ item.value }}</a
                >
                <span v-else class="footer-contact__value">{{
                  item.value
                }}</span>
              </li>
            </ul>
          </div>

          <div class="footer-columns">
            <div class="footer-col">
              <!-- footer 标题用 h2：页面大纲 h1 之后直接是 footer，h4 跳级（axe heading-order） -->
              <h2>{{ $t("layout.nav.products") }}</h2>
              <router-link
                v-for="item in seoLandingFooterLinks"
                :key="item.to"
                :to="item.to"
              >
                {{ $t(item.labelKey) }}
              </router-link>
            </div>

            <div class="footer-col">
              <h2>{{ $t("layout.nav.solutions") }}</h2>
              <router-link to="/products">{{
                $t("layout.solutions.ecommerce")
              }}</router-link>
              <router-link to="/products">{{
                $t("layout.solutions.gaming")
              }}</router-link>
              <router-link to="/products">{{
                $t("layout.solutions.finance")
              }}</router-link>
              <router-link to="/products">{{
                $t("layout.solutions.overseas")
              }}</router-link>
            </div>

            <div class="footer-col">
              <h2>{{ $t("layout.footer.support") }}</h2>
              <router-link to="/notices">{{
                $t("layout.footer.siteAnnouncements")
              }}</router-link>
              <router-link to="/help">{{
                $t("layout.nav.helpCenter")
              }}</router-link>
              <a :href="consoleUrl('/client/tickets')">{{
                $t("layout.footer.ticketSystem")
              }}</a>
              <router-link to="/about">{{
                $t("layout.nav.aboutUs")
              }}</router-link>
            </div>

            <div class="footer-col">
              <h2>{{ $t("layout.footer.account") }}</h2>
              <a :href="consoleUrl('/client/register')">{{
                $t("layout.user.registerFree")
              }}</a>
              <a :href="consoleUrl('/client/login')">{{
                $t("layout.user.accountLogin")
              }}</a>
              <a :href="consoleUrl('/client/dashboard')">{{
                $t("layout.user.enterConsole")
              }}</a>
              <a :href="consoleUrl('/client/verification')">{{
                $t("layout.user.realNameVerification")
              }}</a>
            </div>

            <!-- 开源入口：AGPL 第 13 条要求向网络用户提供源码获取途径，
                 未修改部署指回官方仓库即可，修改版须在本站提供对应源码。 -->
            <div class="footer-col">
              <h2>{{ $t("openSource.kicker") }}</h2>
              <router-link to="/open-source">{{
                $t("openSource.footer.version")
              }}</router-link>
              <a
                :href="repositoryUrl"
                target="_blank"
                rel="noopener noreferrer"
                >{{ $t("openSource.footer.repository") }}</a
              >
            </div>
          </div>
        </div>

        <div class="footer-bottom">
          <div class="footer-lang" role="group" aria-label="Language">
            <button
              v-for="item in languageList"
              :key="String(item.value)"
              type="button"
              class="footer-lang__item"
              :class="{ 'is-active': locale === item.value }"
              :aria-busy="localeSwitching ? 'true' : undefined"
              @click="handleLocaleCommand(String(item.value))"
            >
              {{ item.content }}
            </button>
          </div>
          <p>
            &copy; {{ new Date().getFullYear() }} {{ appStore.siteName }}. All
            rights reserved.
          </p>
          <p
            v-if="
              appStore.valueAddedLicense ||
              appStore.icpRecord ||
              appStore.publicSecurityRecord
            "
            class="footer-bottom__meta"
          >
            <span v-if="appStore.valueAddedLicense">
              {{ $t("layout.footer.valueAddedLicense") }}
              <a
                class="footer-bottom__link"
                :href="appStore.valueAddedLicenseLink"
                target="_blank"
                rel="noopener noreferrer"
                >{{ appStore.valueAddedLicense }}</a
              >
            </span>
            <span v-if="appStore.icpRecord">
              {{ $t("layout.footer.icpRecord") }}
              <a
                class="footer-bottom__link"
                :href="appStore.icpFilingLink"
                target="_blank"
                rel="noopener noreferrer"
                >{{ appStore.icpRecord }}</a
              >
            </span>
            <span v-if="appStore.publicSecurityRecord">
              {{ $t("layout.footer.publicSecurityRecord") }}
              <a
                class="footer-bottom__link"
                :href="appStore.publicSecurityFilingLink"
                target="_blank"
                rel="noopener noreferrer"
                >{{ appStore.publicSecurityRecord }}</a
              >
            </span>
          </p>
        </div>
      </div>
    </footer>
    <CookieConsentBanner />
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { useRoute } from "vue-router";
import { ElIcon } from "element-plus/es/components/icon/index.mjs";
import {
  ArrowDown,
  Box,
  CircleClose,
  Monitor,
  User,
  Wallet,
} from "@element-plus/icons-vue";
import { useAppStore } from "@/stores/app";
import { useUserStore } from "@/stores/user";
import { buildSupportContacts } from "@/data/supportContacts";
import { buildIndustrySolutions } from "@/data/homeSolutions";
import { seoLandingFooterLinks } from "@/data/seoLandingMeta";
// t 必须在这里导入：script 里多处直接用 t('layout.nav.*') 构造导航与页脚文案。
// 之前这行 import 被写在了 <template> 之外（文件第 1 行），Vue 的 SFC 解析器会直接忽略，
// 于是 setup 阶段抛 ReferenceError: t is not defined，整个布局挂掉、官网整页白屏。
import { languageList, t } from "@/locales";
import { useLocale } from "@/locales/useLocale";
// 函数式 API 不走 unplugin 组件解析，必须显式 import（样式由 bootstrap 全局引入）
import { ElMessage } from "element-plus/es/components/message/index.mjs";
import { applyRouteMetaFor } from "@/app/router/guards";
import { buildConsoleUrl, isConsolePath } from "@/utils/consoleUrl";
import { useNavProductMenu } from "./useNavProductMenu";
import { useNavContentMenu } from "./useNavContentMenu";
import MegaMenuSkeleton from "./MegaMenuSkeleton.vue";
import SkeletonBlock from "@/components/common/SkeletonBlock.vue";
import CookieConsentBanner from "@/components/common/CookieConsentBanner.vue";
import RouteLoadingFallback from "@/components/common/RouteLoadingFallback.vue";
import { getToken } from "@/utils/auth";

const route = useRoute();
const appStore = useAppStore();
const userStore = useUserStore();
// 登录态恢复中：有 token 但用户信息尚未返回，顶栏用户区用骨架占位
const userInfoPending = ref(
  typeof window !== "undefined" && Boolean(getToken()),
);
// 开源仓库地址：页脚「开源仓库」外链，与 README、/open-source 页面保持同一口径
const repositoryUrl = "https://github.com/25Cloud/TuraIDC";

// 首页判定：仅首页的 Hero 会与头部拼接，其他页面保持常规白底头部。
// 首页是 "/" 下的子路由（name=WwwHome，path=""），fullPath 即 "/"。
const isHomeRoute = computed(
  () => route.path === "/" || String(route.name || "") === "WwwHome",
);

// 登录态恢复放到 onMounted，避免 setup 顶层产生路由跳转副作用
// 跨端口登录传递仍走 query _token（与控制台 v4-console 约定保持一致），收到后立即持久化并从 URL 剥离
onMounted(() => {
  // 仅在本地已有 token 时才拉取用户信息，避免未登录时触发 401；
  // 有 token 时用户区先显示等尺寸骨架，请求结束（成功或失败）后再切真实内容
  userStore
    .fetchUserInfo()
    .catch(() => {})
    .finally(() => {
      userInfoPending.value = false;
    });
});

const navProductMenu = useNavProductMenu();
const {
  productTypes: navProductTypes,
  activeType: navActiveType,
  activeTypeValue: navActiveTypeValue,
  activeTypeLabel: navActiveTypeLabel,
  activeGroups: navActiveGroups,
  getGroupsForType: navGetGroupsForType,
  loading: navLoading,
  groupsPending: navGroupsPending,
  groupsError: navGroupsError,
  reloadGroups: navReloadGroups,
  activateType: navActivateType,
  loadGroupsForType: navLoadGroupsForType,
  init: navProductInit,
} = navProductMenu;
/**
 * 下拉骨架的分组条数取真实分组数。
 *
 * 目录接口的每个一级分类都带 group_count（实测 1~13 不等），此前骨架固定画 6 条：
 * 分组多的目录数据回来时整块往下撑，分组少的又先撑高再塌下去，
 * 用户看到的就是「明明很快就回来，却要先卡一下」。取 group_count 后骨架与真实
 * 内容同高，出数据时不再跳动；拿不到 group_count 时退回 6 条。
 */
const navActiveGroupCount = computed(() => {
  const count = Number(navActiveType.value?.group_count || 0);
  return count > 0 ? count : 6;
});

/**
 * 移动端展开一级分类时的三级分组骨架条数：取该一级分类的 group_count，再补上
 * 「查看全部」那一行——真实列表是 1 条查看全部 + group_count 条分组，骨架少算
 * 这一条就永远比真实内容矮一行，数据回来时还会跳一次。
 *
 * 与桌面端 mega-menu 的 navActiveGroupCount 是同一病根的同一种修法——这里此前
 * 固定画 4 行；行高也按真实项（.mobile-third-level-item 实测 33px）对齐。
 */
function mobileGroupSkeletonCount(type) {
  const count = Number(type?.group_count || 0);

  // group_count 拿不到时退回 4+1（与旧固定值口径一致）；
  // 拿得到时 +1 是「查看全部」。
  return count > 0 ? count + 1 : 5;
}
const navNoticesMenu = useNavContentMenu("notice");
const {
  items: navNoticesItems,
  loading: navNoticesLoading,
  error: navNoticesError,
  reload: navReloadNotices,
  categories: navNoticesCategories,
  activeCategory: navNoticesActiveCategory,
  filteredItems: navNoticesFiltered,
  activateCategory: navNoticesActivateCategory,
} = navNoticesMenu;
const navHelpMenu = useNavContentMenu("help");
const {
  items: navHelpItems,
  loading: navHelpLoading,
  error: navHelpError,
  reload: navReloadHelp,
  categories: navHelpCategories,
  activeCategory: navHelpActiveCategory,
  filteredItems: navHelpFiltered,
  activateCategory: navHelpActivateCategory,
} = navHelpMenu;

const mobileNavVisible = ref(false);
const mobileActiveFirstLevel = ref("products");
const mobileExpandedType = ref("");
const headerScrolled = ref(false);
/**
 * 首页未滚动时，头部改为「融入 Hero」的浮层态。
 *
 * 首页 Hero 有背景图 + 左磨砂右透出的遮罩，而头部是不透明白底、又正好紧贴
 * Hero 上沿，会在图片顶部横切出一条硬边，看上去像两块拼起来的。
 * 这里让头部在首页顶部改用与 Hero 一致的磨砂渐变，滚动离开后再恢复白底
 * （滚动后内容会顶上来，必须靠实底保证可读）。
 */
const headerOverlay = computed(
  () => isHomeRoute.value && !headerScrolled.value,
);
const isMobile = ref(
  typeof window === "undefined" ? false : window.innerWidth <= 960,
);
const logoLoadFailed = ref(false);
const footerLogoLoadFailed = ref(false);
// 头像加载失败时置位，回退显示首字母头像
const userAvatarLoadFailed = ref(false);

const userAvatarInitial = computed(() => {
  if (!userStore.isLoggedIn) return "";
  const info = userStore.info;
  const name = (
    info?.nickname ||
    info?.display_name ||
    info?.email ||
    ""
  ).trim();
  return name ? name.charAt(0).toUpperCase() : "U";
});

/**
 * 头像地址来自用户资料，只接受 https 或站内相对路径。
 * 其余（http 明文、data:、javascript: 等）一律丢弃，避免混合内容与非法协议。
 */
function isSafeAvatarUrl(url) {
  if (!url) return false;
  if (url.startsWith("//")) return false; // 协议相对地址可能指向任意域名
  if (url.startsWith("/")) return true; // 站内相对路径
  return /^https:\/\//i.test(url);
}

const userAvatarUrl = computed(() => {
  if (!userStore.isLoggedIn) return "";
  const info = userStore.info;
  const url = (info?.avatar || "").trim();
  return isSafeAvatarUrl(url) ? url : "";
});

const userDisplayName = computed(() => {
  if (!userStore.isLoggedIn) return "";
  const info = userStore.info;
  return (info?.nickname || info?.display_name || info?.email || "").trim();
});

function handleUserMenuCommand(command) {
  if (command === "logout") {
    userStore.logout().then(() => {
      window.location.reload();
    });
  } else {
    window.location.href = command;
  }
}

// 轻量自定义用户下拉（替代 el-dropdown，避免 element-plus popper 机制进首屏）
const userMenuOpen = ref(false);
const mobileUserMenuOpen = ref(false);
const userMenuTriggerRef = ref(null);

const activeLanguageLabel = computed(
  () =>
    languageList.value.find((item) => item.value === locale.value)?.content ||
    locale.value,
);
const mobileUserMenuTriggerRef = ref(null);

function toggleUserMenu() {
  userMenuOpen.value = !userMenuOpen.value;
}

function toggleMobileUserMenu() {
  mobileUserMenuOpen.value = !mobileUserMenuOpen.value;
}

function onUserMenuCommand(command) {
  userMenuOpen.value = false;
  mobileUserMenuOpen.value = false;
  handleUserMenuCommand(command);
}

function closeUserMenusOnOutside(event) {
  const desktopRoot = userMenuTriggerRef.value;
  const mobileRoot = mobileUserMenuTriggerRef.value;
  const insideDesktop = desktopRoot && desktopRoot.contains(event.target);
  const insideMobile = mobileRoot && mobileRoot.contains(event.target);
  if (!insideDesktop && !insideMobile) {
    userMenuOpen.value = false;
    mobileUserMenuOpen.value = false;
  }
}

function closeUserMenusOnEscape(event) {
  if (event.key === "Escape") {
    userMenuOpen.value = false;
    mobileUserMenuOpen.value = false;
  }
}

// Esc 同时关掉顶栏下拉与用户菜单，两个浮层不该各挂一个全局监听
function handleDocumentKeydown(event) {
  closeUserMenusOnEscape(event);
  handleHeaderEscape(event);
}

const activeMenuId = ref(null);
// 面板是被悬停展开的还是被点击展开的：鼠标用户本来就是先悬停再点导航项，
// 这时点击不该把面板关掉；只有本来就是点开的，再次点击才算收起。
const megaMenuOpenSource = ref(null);
const headerRef = ref(null);
let megaMenuCloseTimer = null;
let megaMenuOpenTimer = null;
const MEGA_MENU_OPEN_DELAY = 120;

function openMegaMenu(menuId, source = "hover") {
  clearTimeout(megaMenuCloseTimer);
  clearTimeout(megaMenuOpenTimer);
  activeMenuId.value = menuId;
  megaMenuOpenSource.value = source;
  if (menuId === "products") {
    navProductInit();
  } else if (menuId === "notices") {
    navNoticesMenu.init();
  } else if (menuId === "help") {
    navHelpMenu.init();
  }
}

/**
 * 悬停一律开面板，包括当前页所属的那一项。
 *
 * 之前这里对「已激活项」做了反向处理：人在 /products 时悬停「产品」会主动收起，
 * 于是「进了产品页就再也拉不开产品下拉」——而这恰恰是用户最想横向换目录的时刻。
 */
function handleNavHover(item) {
  if (!item.menuId) {
    scheduleCloseMegaMenu();
    return;
  }

  // 延迟打开，避免鼠标快速滑过导航时触发菜单与接口拉取
  clearTimeout(megaMenuOpenTimer);
  megaMenuOpenTimer = setTimeout(() => {
    openMegaMenu(item.menuId);
  }, MEGA_MENU_OPEN_DELAY);
}

// 键盘 Tab 进导航时同样展开，否则下拉只有鼠标能打开
function handleNavFocus(item) {
  if (item.menuId) {
    openMegaMenu(item.menuId, "focus");
  }
}

/**
 * 点击带下拉的导航项只开关面板，不直接跳页。
 *
 * 悬停路径下菜单早就展开了，点导航项本就不该跳走；而触屏与键盘几乎没有 hover，
 * 让点击直接跳页就等于这套下拉完全不可达。一级入口统一放在面板里的
 * 「全部产品 / 查看全部」上，三个面板同一种模式。
 *
 * 这里用 router-link 的 custom 渲染自己接管导航：默认写法下 router-link
 * 内部先跳页、我们后 preventDefault，点击就会一边跳走一边开关，面板刚开就没了。
 */
function onNavItemClick(item, event, navigate) {
  if (!item.menuId) {
    navigate(event);
    return;
  }

  event.preventDefault();
  if (
    activeMenuId.value === item.menuId &&
    megaMenuOpenSource.value === "click"
  ) {
    scheduleCloseMegaMenu();
    return;
  }
  openMegaMenu(item.menuId, "click");
}

// 焦点离开整个头部（含下拉面板）才收起，在面板内部移动焦点不算离开
function handleHeaderFocusOut(event) {
  const nextTarget = event.relatedTarget;
  if (nextTarget && headerRef.value?.contains(nextTarget)) {
    return;
  }
  scheduleCloseMegaMenu();
}

function handleHeaderEscape(event) {
  if (event.key !== "Escape") {
    return;
  }
  closeMegaMenu();
}

function keepMegaMenu() {
  clearTimeout(megaMenuCloseTimer);
  clearTimeout(megaMenuOpenTimer);
}

function closeMegaMenu() {
  clearTimeout(megaMenuCloseTimer);
  clearTimeout(megaMenuOpenTimer);
  activeMenuId.value = null;
  megaMenuOpenSource.value = null;
}

function scheduleCloseMegaMenu() {
  clearTimeout(megaMenuCloseTimer);
  clearTimeout(megaMenuOpenTimer);
  megaMenuCloseTimer = setTimeout(closeMegaMenu, 180);
}

/**
 * 顶栏产品菜单的一级分组地址：/products/{typeSlug}。
 * 地址段必须用 slug（可自定义、与选购页路由一致），老数据没有 slug 才退回 code。
 */
function resolveTypePath(type) {
  const typeSlug = String(type?.slug || type?.value || "").trim();
  return typeSlug ? `/products/${encodeURIComponent(typeSlug)}` : "/products";
}

/**
 * 顶栏 / 手机菜单里的二级分组地址：/products/{typeSlug}/{groupId}。
 * 此前这里拼的是旧的查询写法 /products?type=...&group=...，与统一后的路径路由不一致。
 */
function resolveGroupPath(group) {
  const typeSlug = String(
    group.first_product_group_slug || group.first_product_group_code || "",
  ).trim();
  const groupId = Number(group.id || 0);
  if (!typeSlug || !groupId) {
    return "/products";
  }
  return `/products/${encodeURIComponent(typeSlug)}/${groupId}`;
}

function formatDate(value) {
  if (!value) return "";
  const str = String(value);
  return str.slice(0, 10);
}

// 产品选购页隐藏页脚，避免干扰购买流程
const { changeLocale, localeSwitching, locale } = useLocale();
// 语言切换：目标语言包按需加载，加载失败回退当前语言并提示（成功时调用方无需感知）
async function handleLocaleCommand(value) {
  const applied = await changeLocale(String(value ?? ""));
  if (!applied && !localeSwitching.value) {
    ElMessage.warning(t("common.localeLoadFailed"));
  }
}
// 语言切换不产生路由跳转（afterEach 只在路由切换时同步 meta），这里补一次
// 重写：路由 meta 的 title/description 是读取时调用的函数字段，重写时取到
// 当前语言文案；切回原语言自然还原。
watch(locale, () => applyRouteMetaFor(route));
const hideFooter = computed(() => {
  const path = route.path;
  return path === "/products" || path.startsWith("/products/");
});

// 导航与「其他入口」文案跟着语言切换走：t() 必须在 computed 里调用，
// 模块顶层求值只会拿到首屏语言，切换后仍是旧语言。
const navigationItems = computed(() => [
  { to: "/", label: t("layout.nav.home"), match: ["WwwHome"] },
  {
    to: "/products",
    label: t("layout.nav.products"),
    match: [
      // 仅保留 routes.ts 实际存在的路由名。WwwProductsPurchaseWithChild 在
      // routes.ts 中不存在（四段购买地址已合并为 WwwProductsPurchase），
      // 属于指向不存在路由名的死键，已清理；且 isNavActive 对「商品」项
      // 按路径前缀判定（route.meta.seoLanding 一并计入），本名单对该项
      // 实际不参与判定。
      "WwwProducts",
      "WwwProductsPurchase",
      "WwwProductDetail",
    ],
    menuId: "products",
  },
  {
    to: "/solutions",
    label: t("layout.nav.solutions"),
    match: ["WwwSolutions", "WwwSolutionDetail"],
    menuId: "solutions",
  },
  {
    to: "/notices",
    label: t("layout.nav.notices"),
    match: ["WwwNotices", "WwwNoticeDetail"],
    menuId: "notices",
  },
  {
    to: "/help",
    label: t("layout.nav.help"),
    match: ["WwwHelp", "WwwHelpDetail"],
    menuId: "help",
  },
  {
    to: "/about",
    label: t("layout.nav.aboutUs"),
    match: ["WwwAbout"],
    menuId: "about",
  },
]);

// 顶栏「解决方案」下拉的条目，与首页方案区共用同一份数据
const navSolutionItems = computed(() => buildIndustrySolutions());

const aboutQuickLinks = computed(() => [
  {
    to: "/about",
    title: t("layout.nav.aboutUs"),
    desc: t("layout.footer.aboutIntro"),
  },
  {
    to: "/client/tickets",
    title: t("layout.footer.ticketSupport"),
    desc: t("layout.footer.supportTicket"),
  },
  {
    to: "/help",
    title: t("layout.footer.helpDocs"),
    desc: t("layout.footer.helpGuide"),
  },
  {
    to: "/notices",
    title: t("layout.footer.noticeUpdates"),
    desc: t("layout.footer.noticeUpdates"),
  },
]);

const logoSrc = computed(() =>
  appStore.brandingResolved ? appStore.siteLogo || "/branding/logo.png" : "",
);
// 页脚联系方式的固定三行：配置未到时按这三行画骨架，行数与真实联系人一致
const footerContactLabelKeys = [
  "help.support.officialQqGroup",
  "help.support.partnershipEmail",
  "help.support.serviceHours",
];
const supportContacts = computed(() =>
  buildSupportContacts({
    serviceQqGroup: appStore.serviceQqGroup,
    serviceEmail: appStore.serviceEmail,
    serviceHours: appStore.serviceHours,
  }),
);

function consoleUrl(path) {
  return buildConsoleUrl(path);
}

function isNavActive(item) {
  // 商品相关的路由名有好几个（产品类型页、分组页、商品详情、SEO 落地页），
  // 逐个列 match 容易漏；这里对「商品」项直接按路径前缀判定，其余仍走 match 名单。
  if (item.menuId === "products") {
    return (
      route.path === "/products" ||
      route.path.startsWith("/products/") ||
      Boolean(route.meta?.seoLanding)
    );
  }

  return item.match.includes(route.name);
}

function handleLogoError() {
  logoLoadFailed.value = true;
}

function handleFooterLogoError() {
  footerLogoLoadFailed.value = true;
}

watch(logoSrc, () => {
  logoLoadFailed.value = false;
  footerLogoLoadFailed.value = false;
});

function closeMobileMenu() {
  mobileNavVisible.value = false;
}

let scrollRaf = null;
function handleScroll() {
  // rAF 合并，一帧只处理一次滚动
  if (scrollRaf) return;
  scrollRaf = requestAnimationFrame(() => {
    scrollRaf = null;
    if (typeof window === "undefined") return;
    headerScrolled.value = window.scrollY > 8;
  });
}

function handleResize() {
  if (typeof window === "undefined") return;
  const nextMobile = window.innerWidth <= 960;
  if (nextMobile === isMobile.value) return;
  isMobile.value = nextMobile;
  if (!isMobile.value) {
    closeMobileMenu();
  }
}

watch(
  () => route.fullPath,
  () => {
    closeMobileMenu();
    closeMegaMenu();
    mobileExpandedType.value = "";
  },
);

watch(mobileNavVisible, (visible) => {
  if (visible) {
    document.body.style.overflow = "hidden";
    mobileExpandedType.value = "";
    navProductInit();
    navNoticesMenu.init();
    navHelpMenu.init();
  } else {
    document.body.style.overflow = "";
  }
});

onMounted(() => {
  handleScroll();
  handleResize();
  window.addEventListener("scroll", handleScroll, { passive: true });
  window.addEventListener("resize", handleResize, { passive: true });
  document.addEventListener("pointerdown", closeUserMenusOnOutside);
  document.addEventListener("keydown", handleDocumentKeydown);
});

onBeforeUnmount(() => {
  window.removeEventListener("scroll", handleScroll);
  window.removeEventListener("resize", handleResize);
  document.removeEventListener("pointerdown", closeUserMenusOnOutside);
  document.removeEventListener("keydown", handleDocumentKeydown);
  if (scrollRaf) cancelAnimationFrame(scrollRaf);
  scrollRaf = null;
  document.body.style.overflow = "";
  clearTimeout(megaMenuCloseTimer);
  clearTimeout(megaMenuOpenTimer);
});
</script>

<style scoped lang="scss">
.website-layout {
  min-height: 100vh;
  display: flex;
  flex-direction: column;
  background: $bg-color;
}

.container {
  width: min(1200px, calc(100% - 48px));
  margin: 0 auto;
}

.site-header {
  position: sticky;
  top: 0;
  z-index: 100;
  height: 64px;
  background: rgba(255, 255, 255, 0.96);
  backdrop-filter: blur(10px);
  -webkit-backdrop-filter: blur(10px);
  border-bottom: 1px solid transparent;
  transition:
    border-color $motion-base ease,
    box-shadow $motion-base ease;
}

.site-header.scrolled {
  border-bottom-color: $divider-color;
  box-shadow: 0 4px 16px rgba(15, 23, 42, 0.05);
}

/*
 * 首页未滚动：头部以「透明浮层」叠在 Hero 之上，不再单独加磨砂。
 *
 * 之前头部用一个 ::before 伪元素叠了一层白 0.74 + blur(22px)，而 Hero 自己的
 * 遮罩（.hero-bg__scrim--frosted）同样是一层白 0.74 + blur(22px)——Hero 通过
 * margin-top:-64px 把背景铺到了头部底下，于是这两层在顶部 64px 里叠在一起，
 * 顶部导航条比下方 Hero 明显更白更糊，横切出一条亮带，就是「看着怪」的来源。
 *
 * 现在头部只负责透明 + 不拦截事件，磨砂完全交给 Hero 遮罩：它（连同其渐变
 * mask）天然覆盖了整个头部区域，上下只有一层磨砂，横竖都连续，不再有亮带
 * 和断层。滚动离开首页（headerOverlay=false）后，头部恢复 .site-header 的
 * 实底白底，与下方内容正常分隔。
 */
.site-header.is-overlay {
  background: transparent;
  backdrop-filter: none;
  -webkit-backdrop-filter: none;
  border-bottom-color: transparent;
  box-shadow: none;
  // 建立层叠上下文，确保透明头部之上的导航内容正确叠在 Hero 遮罩之上
  isolation: isolate;
}

.header-bar {
  display: flex;
  align-items: center;
  height: 100%;
  gap: 0;
}

.logo {
  display: inline-flex;
  align-items: center;
  text-decoration: none;
  flex-shrink: 0;
  min-width: 0;
  width: 148px;
  height: 64px;
}

.logo-image {
  display: block;
  width: 100%;
  max-width: 148px;
  height: 32px;
  object-fit: contain;
  object-position: left center;
}

.logo-fallback {
  display: flex;
  align-items: center;
  height: 32px;
  padding: 0 8px;
  background: $color-primary;
  color: #fff;
  font-size: 14px;
  font-weight: 600;
  border-radius: 3px;
  white-space: nowrap;
}

.main-nav {
  display: flex;
  align-items: center;
  gap: 0;
  margin-left: 32px;
}

.main-nav__link {
  position: relative;
  display: inline-flex;
  align-items: center;
  gap: 3px;
  padding: 0 20px;
  height: 64px;
  color: #374151;
  font-size: 14px;
  font-weight: 500;
  letter-spacing: 0.01em;
  text-decoration: none;
  transition: color 0.16s ease;
}

.main-nav__link::after {
  content: "";
  position: absolute;
  left: 50%;
  bottom: 12px;
  width: 20px;
  height: 2px;
  border-radius: 999px;
  background: $color-primary;
  opacity: 0;
  transform: translateX(-50%) scaleX(0.6);
  transition:
    opacity 0.18s ease,
    transform 0.18s ease;
}

.main-nav__link:hover {
  color: $color-primary;
}

.main-nav__link.is-active {
  color: $color-primary;
  font-weight: 600;
}

.main-nav__link.is-active::after {
  opacity: 1;
  transform: translateX(-50%) scaleX(1);
}

.main-nav__arrow {
  font-size: 11px;
  color: inherit;
  opacity: 0.5;
  transition: opacity 0.16s ease;
}

.main-nav__link:hover .main-nav__arrow {
  opacity: 1;
}

// 下拉现在也能用键盘打开，焦点圈必须自己画，不能只靠浏览器默认轮廓
.main-nav__link:focus-visible,
.mega-type-btn:focus-visible,
.mega-type-more:focus-visible,
.mega-group-card:focus-visible,
.mega-menu__retry:focus-visible,
.header-user-trigger:focus-visible {
  outline: 2px solid $color-primary;
  outline-offset: 2px;
  border-radius: $sm-border-radius;
}

.mega-menu {
  position: fixed;
  top: 64px;
  left: 0;
  right: 0;
  z-index: 90;
  background: #ffffff;
  border-bottom: 1px solid $divider-color;
  box-shadow: 0 6px 20px rgba(15, 23, 42, 0.08);
  max-height: calc(100vh - 80px);
  overflow-y: auto;
}

.mega-menu__inner {
  display: grid;
  grid-template-columns: 200px minmax(0, 1fr);
  min-height: 320px;
}

.mega-menu__types {
  display: flex;
  flex-direction: column;
  padding: 16px 0;
  border-right: 1px solid $divider-color;
  background: #f8fafc;
}

/* 分栏标题：让「产品目录 / 一级分组」在同一屏里直接可辨 */
.mega-menu__col-title {
  display: block;
  padding: 0 20px 8px;
  color: $text-color-disabled;
  font-size: 12px;
  font-weight: 500;
  letter-spacing: 0.04em;
}

.mega-menu__types .mega-menu__col-title {
  margin-bottom: 4px;
}

.mega-menu__groups .mega-menu__col-title {
  grid-column: 1 / -1;
  padding: 8px 20px 4px;
}

.mega-type-btn {
  display: flex;
  align-items: center;
  justify-content: space-between;
  width: 100%;
  padding: 10px 20px;
  border: none;
  background: transparent;
  color: $text-color-secondary;
  font-size: 13px;
  font-weight: 500;
  cursor: pointer;
  transition:
    color 0.14s ease,
    background 0.14s ease;
  text-align: left;
  /* 一级分组现在是指向 /products/{typeSlug} 的链接，去掉默认下划线 */
  text-decoration: none;
}

.mega-type-btn:hover {
  color: $color-primary;
  background: rgba(22, 93, 255, 0.06);
}

.mega-type-btn.active {
  color: $color-primary;
  font-weight: 600;
  background: #ffffff;
  border-right: 2px solid $color-primary;
}

.mega-type-btn__count {
  font-size: 11px;
  color: $text-color-placeholder;
  font-weight: 400;
}

.mega-type-btn.active .mega-type-btn__count {
  color: $color-primary;
}

.mega-type-more {
  display: block;
  padding: 12px 20px 0;
  margin-top: auto;
  font-size: 12px;
  color: $color-primary;
  text-decoration: none;
  font-weight: 500;
  transition: color 0.14s ease;
}

.mega-type-more:hover {
  color: #0e4fcc;
}

.mega-type-desc {
  padding: 0 20px 12px;
  font-size: 12px;
  color: $text-color-placeholder;
  line-height: 1.5;
}

.mega-menu__groups {
  display: grid;
  // 用 minmax(0, 1fr) 而不是 1fr：1fr 的下限是 auto，公告摘要这类长文本
  // （含不可断的片段）会把轨道撑得比容器还宽，面板横向溢出到屏幕外。
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 0;
  padding: 8px 0;
  align-content: start;
}

.mega-group-card {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
  padding: 14px 20px;
  text-decoration: none;
  transition: background 0.14s ease;
}

.mega-group-card:hover {
  background: rgba(22, 93, 255, 0.03);
}

.mega-group-card__name {
  color: $text-color-primary;
  font-size: 13px;
  font-weight: 600;
  transition: color 0.14s ease;
}

.mega-group-card:hover .mega-group-card__name {
  color: $color-primary;
}

.mega-group-card__desc {
  color: $text-color-placeholder;
  font-size: 12px;
  line-height: 1.5;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.mega-menu__col-empty {
  padding: 12px 20px;
  color: $text-color-placeholder;
  font-size: 13px;
}

.mega-menu__empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 12px;
  grid-column: 1 / -1;
  padding: 40px 20px;
  color: $text-color-placeholder;
  font-size: 13px;
  text-align: center;
}

.mega-menu__empty-text {
  margin: 0;
  color: $text-color-placeholder;
  font-size: 13px;
  line-height: 1.5;
}

// 失败态要给得起重试，否则一次抖动就变成死路
.mega-menu__retry {
  padding: 0 14px;
  height: 30px;
  border: 1px solid $border-color;
  border-radius: $sm-border-radius;
  background: $bg-color-card;
  color: $color-primary;
  font-size: 13px;
  font-weight: 500;
  cursor: pointer;
  transition:
    border-color $motion-fast ease,
    background $motion-fast ease;

  &:hover {
    border-color: $color-primary;
    background: $bg-color-hover;
  }
}

.mega-menu-enter-active {
  transition:
    opacity 0.18s ease-out,
    transform 0.18s ease-out;
}

.mega-menu-leave-active {
  transition:
    opacity 0.14s ease,
    transform 0.14s ease;
}

.mega-menu-enter-from,
.mega-menu-leave-to {
  opacity: 0;
  transform: translateY(-6px);
}

.header-actions {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
  margin-left: auto;
}

/* 登录态恢复中的用户胶囊骨架：尺寸/内边距与 .header-user-trigger 完全一致，
   骨架换成真实用户名时不发生产布局跳动 */
.header-user-pending {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 4px 12px 4px 4px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.72);
}

.header-user-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  border-radius: 50%;
  color: #374151;
  text-decoration: none;
  transition:
    color 0.16s ease,
    background 0.16s ease;
}

// 登录后的用户胶囊。头部浮在首页 Hero 之上时整条 header 没有底色，
// 胶囊原本是透明底 + 深灰文字，深色画面上完全看不见。
// 因此常驻半透明白底 —— 浅色 header 上只是一层很淡的底，深色 Hero 上则把文字托起来。
.header-user-trigger {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 4px 12px 4px 4px;
  border: none;
  background: rgba(255, 255, 255, 0.72);
  border-radius: 999px;
  cursor: pointer;
  transition: background 0.16s ease;
  text-decoration: none;
  color: #1f2937;

  .user-avatar-initial {
    width: 34px;
    height: 34px;
    background: #165dff;
    color: #ffffff;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 14px;
    font-weight: 600;
    line-height: 1;
  }

  .user-avatar-img {
    width: 34px;
    height: 34px;
    border-radius: 50%;
    object-fit: cover;
    display: block;
  }

  .header-user-name {
    font-size: 13px;
    font-weight: 500;
    color: #374151;
    white-space: nowrap;
    max-width: 120px;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  &:hover {
    background: rgba(255, 255, 255, 0.92);
  }

  .header-user-arrow {
    font-size: 12px;
    color: #9ca3af;
    transition:
      transform 0.25s ease,
      color 0.16s ease;
  }

  &.is-active .header-user-arrow,
  &:hover .header-user-arrow {
    color: #374151;
  }
}

// 轻量自定义用户下拉（替代 el-dropdown，避免 element-plus popper 机制进首屏）
.user-menu,
.mobile-user-menu {
  position: relative;
}

.user-menu-panel {
  position: absolute;
  top: calc(100% + 8px);
  right: 0;
  z-index: 60;
  min-width: 180px;
  padding: 6px;
  background: $bg-color-card;
  border: 1px solid $border-color;
  border-radius: 6px;
  box-shadow: $shadow-lg;
}

.user-menu-item {
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
  padding: 9px 12px;
  border: none;
  border-radius: 3px;
  background: transparent;
  color: $text-color-primary;
  font-size: 14px;
  font-weight: 500;
  text-align: left;
  cursor: pointer;
  transition:
    background $motion-fast ease,
    color $motion-fast ease;

  .el-icon {
    font-size: 16px;
    color: $text-color-placeholder;
    transition: color $motion-fast ease;
  }

  &:hover {
    background: rgba(22, 93, 255, 0.06);
    color: $color-primary;

    .el-icon {
      color: $color-primary;
    }
  }

  &.is-danger {
    color: $color-danger;

    .el-icon {
      color: $color-danger;
    }
  }

  &.is-danger:hover {
    background: rgba(240, 68, 56, 0.08);
  }
}

.user-menu-divider {
  height: 1px;
  margin: 6px 4px;
  background: $divider-color;
}

.user-menu-fade-enter-active,
.user-menu-fade-leave-active {
  transition:
    opacity 0.2s ease,
    transform 0.2s ease;
  transform-origin: top right;
}

.user-menu-fade-enter-from,
.user-menu-fade-leave-to {
  opacity: 0;
  transform: scaleY(0.85);
}

.mobile-user-menu {
  display: none;

  .mobile-user-icon {
    border: none;
    padding: 0;
    font: inherit;
    cursor: pointer;
  }
}

@media (max-width: 960px) {
  .mobile-user-menu {
    display: block;
  }
}

.header-user-icon.is-avatar {
  background: #165dff;
  color: #ffffff;
}

.header-user-icon:hover {
  color: $color-primary;
  background: rgba(22, 93, 255, 0.06);
}

.header-user-icon.is-avatar:hover {
  color: #ffffff;
  background: #0e4fcc;
  box-shadow: 0 2px 8px rgba(22, 93, 255, 0.3);
}

.user-avatar-initial {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  height: 100%;
  font-size: 14px;
  font-weight: 600;
  line-height: 1;
  letter-spacing: 0;
}

.user-avatar-img {
  width: 100%;
  height: 100%;
  border-radius: 50%;
  object-fit: cover;
  display: block;
}

// 头部浮在首页 Hero 之上时整条 header 没有任何底色，
// 按钮必须自己带底色才读得出来。
// 登录用白色实底 + 主色文字，注册保持主色实底 + 白字，
// 两者在浅色 header 与深色 Hero 上都清晰，也符合「次要 / 主要」的操作层级。
.header-link {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  height: 34px;
  padding: 0 22px;
  margin-left: 4px;
  border: 1px solid rgba(22, 93, 255, 0.32);
  border-radius: 3px;
  background: #ffffff;
  color: #165dff;
  font-size: 13px;
  font-weight: 600;
  text-decoration: none;
  cursor: pointer;
  box-shadow: 0 4px 12px rgba(22, 93, 255, 0.12);
  transition:
    transform 0.16s ease,
    box-shadow 0.16s ease,
    background 0.16s ease,
    border-color 0.16s ease,
    color 0.16s ease;
}

.header-link:hover {
  transform: translateY(-1px);
  border-color: rgba(22, 93, 255, 0.6);
  background: #f5f8ff;
  color: #0e4fcc;
  box-shadow: 0 8px 20px rgba(22, 93, 255, 0.2);
}

.header-register,
.mobile-action-btn.primary {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  height: 34px;
  padding: 0 22px;
  margin-left: 4px;
  border: none;
  border-radius: 3px;
  background: #165dff;
  color: #ffffff;
  font-size: 13px;
  font-weight: 600;
  text-decoration: none;
  cursor: pointer;
  box-shadow: 0 4px 12px rgba(22, 93, 255, 0.2);
  transition:
    transform 0.16s ease,
    box-shadow 0.16s ease,
    background 0.16s ease;
}

.header-register:hover,
.mobile-action-btn.primary:hover {
  transform: translateY(-1px);
  background: #0e4fcc;
  box-shadow: 0 8px 20px rgba(22, 93, 255, 0.28);
}

.mobile-action-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  height: 40px;
  padding: 0 18px;
  border: 1px solid $border-color;
  border-radius: $sm-border-radius;
  background: $bg-color-card;
  color: $text-color-primary;
  font-size: 13px;
  font-weight: 600;
  text-decoration: none;
  transition:
    background-color $motion-fast ease,
    border-color $motion-fast ease,
    box-shadow $motion-fast ease;
}

.mobile-menu-toggle {
  display: none;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  color: $text-color-primary;
  cursor: pointer;
  flex-shrink: 0;
  border: none;
  background: transparent;
  padding: 0;
}

.mobile-user-icon {
  display: none;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  color: #374151;
  text-decoration: none;
  flex-shrink: 0;
  border-radius: 50%;
  transition:
    color 0.16s ease,
    background 0.16s ease;
}

.mobile-user-icon.is-avatar {
  background: #165dff;
  color: #ffffff;
}

.mobile-user-icon:hover {
  color: $color-primary;
  background: rgba(22, 93, 255, 0.06);
}

.mobile-user-icon.is-avatar:hover {
  color: #ffffff;
  background: #0e4fcc;
}

.hamburger {
  display: flex;
  flex-direction: column;
  justify-content: center;
  align-items: center;
  width: 18px;
  height: 18px;
  gap: 4px;
}

.hamburger-line {
  display: block;
  width: 18px;
  height: 2px;
  background: currentColor;
  border-radius: 1px;
  transition:
    transform 0.3s ease,
    opacity 0.3s ease;
  transform-origin: center;
}

.mobile-menu-toggle.is-open {
  .hamburger-line {
    &:nth-child(1) {
      transform: translateY(6px) rotate(45deg);
    }

    &:nth-child(2) {
      opacity: 0;
      transform: scaleX(0);
    }

    &:nth-child(3) {
      transform: translateY(-6px) rotate(-45deg);
    }
  }
}

.mobile-menu-mask {
  position: fixed;
  top: 64px;
  right: 0;
  bottom: 0;
  left: 0;
  background: rgba(0, 0, 0, 0.24);
  z-index: 98;
}

.mobile-menu-panel {
  position: fixed;
  top: 64px;
  left: 0;
  right: 0;
  bottom: 0;
  z-index: 99;
  background: $bg-color-card;
  border-bottom: 1px solid $divider-color;
  overflow-y: auto;
  -webkit-overflow-scrolling: touch;
  scrollbar-width: none;
  -ms-overflow-style: none;
}

.mobile-menu-panel::-webkit-scrollbar {
  display: none;
  width: 0;
  height: 0;
}

.mobile-menu-two-col {
  display: flex;
  min-height: 100%;
}

.mobile-menu-col--left {
  flex-shrink: 0;
  width: 120px;
  background: #f5f7fa;
  border-right: 1px solid $divider-color;
  padding: 8px 0 0;
  display: flex;
  flex-direction: column;
}

// 走查 #14：一级项由无 href 的 <a> 改为 <button type="button">（键盘可达），
// 需要覆盖 button 的浏览器默认样式，视觉与原 <a> 完全一致。
.mobile-first-level-item {
  position: relative;
  display: flex;
  align-items: center;
  width: 100%;
  min-height: 48px;
  padding: 0 16px;
  border: none;
  background: transparent;
  color: $text-color-secondary;
  font-family: inherit;
  font-size: 14px;
  font-weight: 500;
  text-align: left;
  text-decoration: none;
  cursor: pointer;
  transition:
    color 0.15s ease,
    background 0.15s ease;
}

.mobile-first-level-item.active {
  color: $color-primary;
  font-weight: 600;
  background: #ffffff;
}

.mobile-first-level-item.active::before {
  content: "";
  position: absolute;
  left: 0;
  top: 50%;
  transform: translateY(-50%);
  width: 3px;
  height: 16px;
  border-radius: 0 2px 2px 0;
  background: $color-primary;
}

.mobile-menu-col--right {
  flex: 1;
  min-width: 0;
  padding: 8px 16px 16px;
}

.mobile-second-group {
  margin-bottom: 4px;
}

// 手机端「解决方案」二级面板头部：标题 + 描述（对齐桌面 mega-menu 的结构）
.mobile-solutions-head {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 12px 4px 8px;
  border-bottom: 1px solid $divider-color;
}

.mobile-solutions-desc {
  color: $text-color-placeholder;
  font-size: 12px;
  line-height: 1.5;
}

.mobile-second-level-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  width: 100%;
  min-height: 48px;
  padding: 12px 4px;
  border: none;
  background: transparent;
  color: $text-color-primary;
  font-size: 14px;
  font-weight: 500;
  cursor: pointer;
  border-bottom: 1px solid $divider-color;
  transition:
    color 0.15s ease,
    background 0.15s ease;
}

.mobile-second-level-item.active {
  color: $color-primary;
}

.mobile-second-level-item:active {
  background: rgba(0, 0, 0, 0.04);
}

.mobile-second-level-count {
  font-size: 12px;
  color: $text-color-placeholder;
  font-weight: 400;
}

.mobile-second-level-right {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.mobile-second-level-arrow {
  color: #000000;
  transition: transform 0.2s ease;
  transform: rotate(0deg);
}

.mobile-second-level-arrow.expanded {
  transform: rotate(90deg);
}

.mobile-third-level-list {
  padding: 4px 0 8px 12px;
  background: #f9fafb;
  border-radius: 6px;
  margin: 4px 0 8px;
}

.mobile-third-level-item {
  display: block;
  padding: 8px 4px;
  color: $text-color-secondary;
  font-size: 13px;
  text-decoration: none;
  transition: color 0.15s ease;
}

.mobile-third-level-item:hover,
.mobile-third-level-item:active {
  color: $color-primary;
}

.mobile-third-level-item:active {
  background: rgba(0, 0, 0, 0.03);
  border-radius: 4px;
}

/* 手机端一级分组入口：跳到 /products/{typeSlug} 的「查看全部」 */
.mobile-third-level-item--all {
  color: $color-primary;
  font-weight: 500;
}

.mobile-third-level-item--link {
  padding: 10px 4px;
  border-bottom: 1px solid $divider-color;
}

.mobile-view-all {
  display: block;
  padding: 12px 4px 0;
  color: $color-primary;
  font-size: 13px;
  font-weight: 500;
  text-decoration: none;
}

.mobile-menu-skeleton {
  padding-top: 4px;
}

/* 移动端菜单取数占位：行高/分隔线与 .mobile-second-level-item 对齐 */
.mobile-menu-skeleton__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  min-height: 48px;
  padding: 12px 4px;
  border-bottom: 1px solid $divider-color;
}

.mobile-menu-skeleton__sub-row {
  display: flex;
  align-items: center;
  /* 与真实三级项等高（.mobile-third-level-item 实测 33px），
     否则即使条数对了，整块高度仍差十几像素 */
  min-height: 33px;
  padding: 8px 4px;
}

.mobile-user-pending {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
}

.mobile-menu-empty {
  padding: 24px 0;
  text-align: center;
  color: $text-color-placeholder;
  font-size: 13px;
}

.mobile-left-bottom {
  margin-top: auto;
  padding: 12px;
  border-top: 1px solid $divider-color;
}

.mobile-left-login-btn {
  display: block;
  width: 100%;
  padding: 8px 0;
  text-align: center;
  font-size: 13px;
  font-weight: 500;
  color: #ffffff;
  background: $color-primary;
  border-radius: 3px;
  text-decoration: none;
  transition: opacity 0.15s ease;
}

.mobile-left-login-btn:active {
  opacity: 0.85;
}

.mobile-lang-row {
  margin-top: 10px;
}

// 语言切换改为单个下拉：原先四个按钮占地过大（用户反馈）。
// 面板是浅色主题（#f5f7fa 左栏），原按钮组的白字样式在浅底上本就看不清——一并修正为浅色适配。
.mobile-lang-select {
  width: 100%;
  height: 34px;
  padding: 0 8px;
  border: 1px solid $divider-color;
  border-radius: 4px;
  background: #ffffff;
  color: $text-color-primary;
  font-size: 12px;
  line-height: 34px;
  cursor: pointer;
  appearance: none;
  -webkit-appearance: none;
  background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 10 6' fill='none'%3E%3Cpath d='M1 1l4 4 4-4' stroke='rgba(70,83,107,0.55)' stroke-width='1.5' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E");
  background-repeat: no-repeat;
  background-position: right 10px center;
  background-size: 10px 6px;
}

.mobile-lang-select option {
  background: #ffffff;
  color: $text-color-primary;
}

.mobile-action-btn {
  width: 100%;
  height: 40px;
}

.site-main {
  flex: 1;
  position: relative;
  z-index: 1;
}

.site-footer {
  margin-top: auto;
  padding: 56px 0 0;
  background: #f4f7fc;
  border-top: 1px solid $divider-color;
}

.footer-top {
  display: grid;
  grid-template-columns: minmax(260px, 320px) minmax(0, 1fr);
  gap: 64px;
  padding-bottom: 32px;
}

.footer-brand {
  min-width: 0;
}

.footer-brand__desc {
  margin-top: 16px;
  color: $text-color-secondary;
  font-size: 13px;
  line-height: 1.85;
}

.footer-logo {
  display: flex;
  align-items: center;
  min-height: 40px;
  min-width: 148px;
}

.footer-logo-image {
  display: block;
  width: 148px;
  height: 40px;
  max-width: 100%;
  object-fit: contain;
  object-position: left center;
}

.footer-logo-fallback {
  display: flex;
  align-items: center;
  height: 40px;
  padding: 0 10px;
  background: $color-primary;
  color: #fff;
  font-size: 16px;
  font-weight: 600;
  border-radius: 3px;
  white-space: nowrap;
}

.footer-contact {
  display: grid;
  gap: 8px;
  margin: 24px 0 0;
  padding: 0;
  list-style: none;
}

.footer-contact li {
  display: flex;
  align-items: center;
  gap: 12px;
  color: $text-color-secondary;
  font-size: 12px;
  line-height: 1.6;
}

.footer-contact__label {
  flex-shrink: 0;
  color: $text-color-placeholder;
  font-size: 12px;
}

.footer-contact__value {
  color: $text-color-primary;
  font-size: 13px;
  font-weight: 500;
}

.footer-contact__link {
  text-decoration: none;

  &:hover {
    color: $color-primary;
  }
}

.footer-columns {
  display: grid;
  // 第 5 列是「开源」入口（开源版本 / 开源仓库），列宽随内容均分
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 32px;
}

.footer-col {
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-width: 0;
}

.footer-col h2 {
  margin: 0 0 4px;
  color: $text-color-primary;
  /* 视觉保持原 h4 尺寸：footer 标题只是列头，不按 h2 默认样式放大 */
  font-size: 14px;
  font-weight: 600;
}

.footer-col a {
  color: $text-color-secondary;
  font-size: 13px;
  text-decoration: none;
  transition: color 0.16s ease;
}

.footer-col a:hover {
  color: $color-primary;
}

.footer-bottom {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px 24px;
  min-height: 56px;
  padding: 14px 0;
  border-top: 1px solid $divider-color;
  color: $text-color-placeholder;
  font-size: 12px;
}

.footer-lang {
  display: flex;
  /* 390px 下四枚按钮总宽贴近容器上限：间距压缩到 3px，并允许换行兜底，
     保证任何语言组合下按钮文字自身不再折行（配合子项 nowrap）。 */
  flex-wrap: wrap;
  gap: 3px;
  margin-bottom: 10px;
}

.footer-lang__item {
  /* 规格与顶栏触发器/手机 select 统一：字号 12px、圆角 4px，
     纵向 6px 对齐顶栏触发器、横向 8px 对齐手机 select，成钮高度同为 32px。 */
  padding: 6px 8px;
  border: 1px solid var(--td-border-color, rgba(255, 255, 255, 0.28));
  border-radius: 4px;
  background: transparent;
  color: inherit;
  font-size: 12px;
  line-height: 1.5;
  white-space: nowrap;
  cursor: pointer;
}

.footer-lang__item.is-active {
  border-color: currentColor;
  font-weight: 600;
}

.footer-bottom p {
  margin: 0;
}

.footer-bottom__meta {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 8px 16px;
  color: $text-color-placeholder;
}

.footer-bottom__link {
  color: inherit;
  text-decoration: none;

  &:hover {
    color: $color-primary;
    text-decoration: underline;
  }
}

.mobile-menu-mask-enter-active,
.mobile-menu-mask-leave-active,
.mobile-menu-panel-enter-active,
.mobile-menu-panel-leave-active {
  transition:
    opacity 0.16s ease,
    transform 0.16s ease;
}

.mobile-menu-mask-enter-from,
.mobile-menu-mask-leave-to,
.mobile-menu-panel-enter-from,
.mobile-menu-panel-leave-to {
  opacity: 0;
}

.mobile-menu-panel-enter-from,
.mobile-menu-panel-leave-to {
  transform: translateY(-4px);
}

// 顶栏语言切换按钮：全局样式（此前被锁进 1180px media 块，宽屏下裸按钮无样式）
.header-lang__trigger {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 6px 10px;
  border: none;
  border-radius: 4px;
  background: transparent;
  color: #46536b;
  /* 字号与手机 select / 页脚语言按钮统一为 12px（此前 13px 是三处中唯一的离群值） */
  font-size: 12px;
  cursor: pointer;
  transition: background 0.15s ease;
}

.header-lang__trigger:hover {
  background: rgba(22, 93, 255, 0.06);
}

.header-lang__globe {
  opacity: 0.75;
}

// 语言包按需加载期间地球图标微转一圈：加载通常 <100ms，动画作为可感知的等待提示，
// 不改变按钮本身的外观与尺寸（避免切换前视觉跳动）。
.header-lang__globe--switching {
  animation: header-lang-globe-spin 0.8s linear infinite;
}

@keyframes header-lang-globe-spin {
  to {
    transform: rotate(360deg);
  }
}

@media (max-width: 1180px) {
  // 之前这里直接把登录隐藏了，笔记本窄视口下头部只剩「免费注册」，
  // 用户根本找不到登录入口；改成保留按钮、只压缩内边距。
  .header-link {
    display: inline-flex;
    align-items: center;
    padding: 6px 10px;
  }

  .header-register {
    padding: 0 14px;
  }

  .main-nav__link {
    padding: 0 12px;
  }
}

@media (max-width: 960px) {
  .main-nav,
  .header-actions,
  .mega-menu {
    display: none;
  }

  .mobile-menu-toggle {
    display: inline-flex;
  }

  .mobile-user-icon {
    display: inline-flex;
  }

  .header-bar {
    gap: 12px;
  }

  .logo {
    margin-right: auto;
  }

  .footer-top {
    grid-template-columns: 1fr;
    gap: 32px;
  }

  .footer-columns {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 24px 32px;
  }

  .footer-bottom {
    justify-content: flex-start;
  }
}

@media (max-width: 640px) {
  .container {
    width: calc(100% - 24px);
  }

  .logo-image {
    max-width: 138px;
    height: 30px;
  }

  .logo-fallback {
    height: 30px;
    font-size: 13px;
    padding: 0 6px;
  }

  .footer-logo {
    min-width: 120px;
  }

  .footer-logo-image {
    width: 120px;
    height: 32px;
  }

  .footer-logo-fallback {
    height: 32px;
    font-size: 14px;
    padding: 0 8px;
  }

  .mobile-menu-col--right {
    padding-left: 12px;
    padding-right: 12px;
  }

  .mobile-left-bottom {
    padding: 8px;
    padding-bottom: calc(8px + env(safe-area-inset-bottom));
  }

  .footer-top {
    gap: 24px;
    padding-bottom: 24px;
  }

  .footer-columns {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 20px 16px;
  }

  .footer-col {
    min-width: 0;
  }

  .footer-bottom {
    flex-direction: column;
    align-items: flex-start;
    gap: 8px;
    padding-block: 18px;
  }

  .footer-bottom__meta {
    gap: 4px 14px;
  }
}

@media (max-width: 480px) {
  .footer-contact {
    gap: 6px;
  }

  .footer-contact li {
    gap: 8px;
  }

  .footer-columns {
    gap: 18px 12px;
  }

  .footer-col h2 {
    font-size: 13px;
  }

  .footer-col a {
    font-size: 12px;
  }
}
</style>

<style lang="scss">
.mobile-menu-panel::-webkit-scrollbar {
  display: none;
  width: 0;
  height: 0;
}

/* 语言下拉的 popper teleport 到 body，scoped 样式够不着：当前语言项沿用
   全站选中态（主题色 + 加粗），与导航 / 页脚语言按钮的 is-active 一致。 */
.header-lang__popper .el-dropdown-menu__item.is-active {
  color: $color-primary;
  font-weight: 600;
}
</style>
