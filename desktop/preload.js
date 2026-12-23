'use strict';

const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('ispDesktop', {
  refreshFromServer: function () {
    return ipcRenderer.invoke('cache:refresh');
  },
  cacheStats: function () {
    return ipcRenderer.invoke('cache:stats');
  },
  getConfig: function () {
    return ipcRenderer.invoke('app:config');
  },
  openExternalSafe: function (url) {
    return ipcRenderer.invoke('app:openExternal', String(url || ''));
  },
});
