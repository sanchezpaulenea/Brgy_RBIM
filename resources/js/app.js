import { createApp } from 'vue';
import App from './App.vue';
import router from './router';
import { FontAwesomeIcon } from './icons/fontawesome';
import { installStaleBuildRecovery } from './utils/staleBuild';

const app = createApp(App).component('font-awesome-icon', FontAwesomeIcon).use(router);

installStaleBuildRecovery(router);

app.mount('#app');
