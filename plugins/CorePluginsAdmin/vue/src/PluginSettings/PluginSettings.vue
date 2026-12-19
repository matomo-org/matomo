<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <div class="pluginSettings" ref="root">
    <div
      class="card"
      v-for="settings in settingsPerPlugin"
      :id="`${settings.pluginName}PluginSettings`"
      :key="`${settings.pluginName}PluginSettings`"
    >
      <div class="card-content">
        <h2
          class="card-title"
          :id="settings.pluginName"
        >{{ settings.title }}</h2>
        <GroupedSettings
          :group-name="settings.pluginName"
          :settings="settings.settings"
          :all-setting-values="settingValues"
          @change="settingValues[`${settings.pluginName}.${$event.name}`] = $event.value"
        />
        <input
          type="button"
          @click="saveSetting(settings.pluginName)"
          :disabled="isLoading"
          class="pluginsSettingsSubmit btn"
          :value="translate('General_Save')"
        />
        <ActivityIndicator
          :loading="isLoading || isSaving[settings.pluginName]"
        />
      </div>
    </div>
    <PasswordConfirmation
      v-model="showPasswordConfirmModal"
      @confirmed="confirmPassword"
    />
  </div>
</template>

<script lang="ts">
import { defineComponent } from 'vue';
import {
  ActivityIndicator,
  AjaxHelper,
  NotificationsStore,
  translate,
  scrollToAnchorInUrl,
} from 'CoreHome';
import Setting from './Setting';
import SettingsForSinglePlugin from './SettingsForSinglePlugin';
import GroupedSettings from '../GroupedSettings/GroupedSettings.vue';
import PasswordConfirmation from '../PasswordConfirmation/PasswordConfirmation.vue';

const { $ } = window;

const pinnedGeneralSettingsTocHrefs = [
  '#/archivingSettings',
  '#/brandingSettings',
];

function sortGeneralSettingsTableOfContents() {
  const toc = document.getElementById('generalSettingsTOC');
  if (!toc) {
    return;
  }

  Array.from(toc.childNodes).forEach((node) => {
    if (node.nodeType === Node.TEXT_NODE && !node.textContent?.trim()) {
      node.remove();
    }
  });

  const links = Array.from(toc.children).filter(
    (element): element is HTMLAnchorElement => element.tagName === 'A',
  );
  const collator = new Intl.Collator(document.documentElement.lang || undefined, {
    sensitivity: 'base',
    numeric: true,
  });

  links.sort((firstLink, secondLink) => {
    const firstPinnedIndex = pinnedGeneralSettingsTocHrefs.indexOf(
      firstLink.getAttribute('href') || '',
    );
    const secondPinnedIndex = pinnedGeneralSettingsTocHrefs.indexOf(
      secondLink.getAttribute('href') || '',
    );

    if (firstPinnedIndex !== secondPinnedIndex) {
      if (firstPinnedIndex === -1) {
        return 1;
      }
      if (secondPinnedIndex === -1) {
        return -1;
      }
      return firstPinnedIndex - secondPinnedIndex;
    }

    const labelComparison = collator.compare(
      firstLink.textContent?.trim() || '',
      secondLink.textContent?.trim() || '',
    );
    if (labelComparison !== 0) {
      return labelComparison;
    }

    return (firstLink.getAttribute('href') || '').localeCompare(
      secondLink.getAttribute('href') || '',
    );
  });

  links.forEach((link) => {
    link.remove();
  });
  links.forEach((link) => {
    toc.appendChild(document.createTextNode(' '));
    toc.appendChild(link);
  });
  toc.appendChild(document.createTextNode(' '));
}

export interface PluginSettingsState {
  isLoading: boolean;
  isSaving: Record<string, boolean>;
  showPasswordConfirmModal: boolean;
  settingsToSave: null|string; // name of plugin whose settings to save
  settingsPerPlugin: SettingsForSinglePlugin[];
  settingValues: Record<string, unknown>;
}

export default defineComponent({
  props: {
    mode: {
      type: String,
      default: '',
    },
  },
  components: {
    PasswordConfirmation,
    ActivityIndicator,
    GroupedSettings,
  },
  data(): PluginSettingsState {
    return {
      isLoading: true,
      isSaving: {},
      showPasswordConfirmModal: false,
      settingsToSave: null,
      settingsPerPlugin: [],
      settingValues: {},
    };
  },
  created() {
    sortGeneralSettingsTableOfContents();

    AjaxHelper.fetch({
      method: this.apiMethod,
    }).then((settingsPerPlugin: SettingsForSinglePlugin[]) => {
      this.isLoading = false;
      this.settingsPerPlugin = settingsPerPlugin;

      settingsPerPlugin.forEach((settings) => {
        settings.settings.forEach((setting) => {
          this.settingValues[`${settings.pluginName}.${setting.name}`] = setting.value;
        });
      });

      scrollToAnchorInUrl();

      this.addSectionsToTableOfContents();
    }).catch(() => {
      this.isLoading = false;
    });
  },
  computed: {
    apiMethod(): string {
      return this.mode === 'admin'
        ? 'CorePluginsAdmin.getSystemSettings'
        : 'CorePluginsAdmin.getUserSettings';
    },
    saveApiMethod(): string {
      return this.mode === 'admin'
        ? 'CorePluginsAdmin.setSystemSettings'
        : 'CorePluginsAdmin.setUserSettings';
    },
  },
  methods: {
    addSectionsToTableOfContents() {
      const $toc = $('#generalSettingsTOC');
      if (!$toc.length) {
        return;
      }

      const settingsPerPlugin = this.settingsPerPlugin as SettingsForSinglePlugin[];
      settingsPerPlugin.forEach((settingsForPlugin) => {
        const { pluginName, settings } = settingsForPlugin;
        if (!pluginName) {
          return;
        }

        if (pluginName === 'CoreAdminHome' && settings) {
          settings.filter((s) => s.introduction).forEach((s) => {
            $toc.append(`<a href="#/${pluginName}PluginSettings">${s.introduction}</a> `);
          });
        } else {
          $toc.append(`<a href="#/${pluginName}">${pluginName.replace(/([A-Z])/g, ' $1').trim()}</a> `);
        }
      });

      sortGeneralSettingsTableOfContents();
    },
    confirmPassword(password: string) {
      this.showPasswordConfirmModal = false;
      this.save(this.settingsToSave as string, password);
    },
    saveSetting(requestedPlugin: string) {
      if (this.mode === 'admin') {
        this.settingsToSave = requestedPlugin;
        this.showPasswordConfirmModal = true;
      } else {
        this.save(requestedPlugin);
      }
    },
    save(requestedPlugin: string, password?: string) {
      const { saveApiMethod } = this;

      this.isSaving[requestedPlugin] = true;

      const settingValuesPayload = this.getValuesForPlugin(requestedPlugin);

      AjaxHelper.post(
        { method: saveApiMethod },
        { settingValues: settingValuesPayload, passwordConfirmation: password },
      ).then(() => {
        this.isSaving[requestedPlugin] = false;

        const notificationInstanceId = NotificationsStore.show({
          message: translate('CoreAdminHome_PluginSettingsSaveSuccess'),
          id: 'generalSettings',
          context: 'success',
          type: 'transient',
        });
        NotificationsStore.scrollToNotification(notificationInstanceId);
      }).catch(() => {
        this.isSaving[requestedPlugin] = false;
      });

      this.settingsToSave = null;
    },
    getValuesForPlugin(requestedPlugin: string) {
      const values: Record<string, Setting[]> = {};
      if (!values[requestedPlugin]) {
        values[requestedPlugin] = [];
      }

      Object.entries(this.settingValues).forEach(([key, value]) => {
        const [pluginName, settingName] = key.split('.');
        if (pluginName !== requestedPlugin) {
          return;
        }

        let postValue = value;
        if (postValue === false) {
          postValue = '0';
        } else if (postValue === true) {
          postValue = '1';
        }

        if (Array.isArray(postValue) && postValue.length === 0) {
          postValue = '__empty__';
        }

        values[pluginName].push({
          name: settingName,
          value: postValue,
        });
      });

      return values;
    },
  },
});
</script>
