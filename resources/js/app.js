import './bootstrap';
import './ui-controls';
// Emit a local, versioned classic script for layouts that need dialogs before modules run.
import.meta.glob(['../../node_modules/sweetalert2/dist/sweetalert2.all.min.js'], { eager: true, query: '?url', import: 'default' });
import './media-picker-loader.js';
import './tooltip.js';

document.addEventListener('click', (event) => {
    const spoiler = event.target instanceof Element ? event.target.closest('[data-spoiler]') : null;

    if (!(spoiler instanceof HTMLElement)) {
        return;
    }

    spoiler.classList.toggle('is-revealed');
});

import './device-preferences.js';

import './dynamic-lists.js';
import './background-run-notice.js';

import './list-controls';
import './admin-media-list';
import './bulk-editor';
import './record-editor';
import './allocation-tally';
import './product-allocation';
import './product-allocation-editor';
import './allocation-remainder';
import './workshop-equipment-checkout';
import './workshop-delivery';
import './workshop-hold-countdown';
import './workshop-booking';
import './workshop-line';
import './product-item-link';
import './user-selector-inline';
import './product-materials';
import './product-variant-editor';
import './product-stock-adjustment';
import './expense-product-purchases';
import './expense-duplicate-check';
import './document-product-editor';
import './store-order-invoice';

import './reminder-list';
import './invoice-allocation-list';

import './list-reorder';

import './allocation-plan-preview';
import './invoice-allocation-calculator';

import './invoice-allocation-editor';

import './drawing-type-picker';

import './online-visitors';

import './product-postage-preview';

import './sidebar-search';
import './sidebar-navigation-feedback';
import './expense-drop';

import './square-apple-pay';

import './workplan-layout';

import './deployment-status';

import './workplan-checkoff';

import './admin-ai';
import './admin-view-as';
import './admin-user-organisations';
import './account-organisation-settings';
import './expense-import-queue';
import './admin-dashboard-actions';

import './form-keyboard';

import './newsletter-header-copy';
import './workshop-task-copy';
