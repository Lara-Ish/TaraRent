/**
 * RentConnect - Real-time Notifications Client Handler
 * Manages notification badge, panel toggle, AJAX retrieval, and mark-as-read actions.
 */
(function() {
  let isFetching = false;

  function getNotificationIcon(type) {
    switch (type) {
      case 'payment':
        return '<div class="notif-icon-circle notif-icon-payment"><i data-lucide="receipt"></i></div>';
      case 'maintenance':
        return '<div class="notif-icon-circle notif-icon-maintenance"><i data-lucide="wrench"></i></div>';
      case 'report':
        return '<div class="notif-icon-circle notif-icon-announcement"><i data-lucide="file-text"></i></div>';
      case 'announcement':
        return '<div class="notif-icon-circle notif-icon-announcement"><i data-lucide="bell"></i></div>';
      case 'account':
      default:
        return '<div class="notif-icon-circle notif-icon-account"><i data-lucide="user-round"></i></div>';
    }
  }

  function escapeHtml(str) {
    if (!str) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  window.loadNotifications = function(silent = false) {
    if (isFetching) return;
    isFetching = true;

    fetch('api/notification_api.php?action=list')
      .then(res => res.json())
      .then(data => {
        isFetching = false;
        if (data.status === 'success') {
          renderNotifications(data);
        }
      })
      .catch(err => {
        isFetching = false;
        if (!silent) console.error('Failed to load notifications:', err);
      });
  };

  function renderNotifications(data) {
    const unreadCount = data.unread_count || 0;
    const badge = document.getElementById('notificationBadge');
    const unreadPill = document.getElementById('notificationUnreadPill');
    const listContainer = document.getElementById('notificationListContainer');

    // Update unread badge on bell button
    if (badge) {
      if (unreadCount > 0) {
        badge.textContent = unreadCount > 99 ? '99+' : unreadCount;
        badge.style.display = 'flex';
      } else {
        badge.style.display = 'none';
      }
    }

    // Update unread counter pill inside dropdown header
    if (unreadPill) {
      if (unreadCount > 0) {
        unreadPill.textContent = `${unreadCount} new`;
        unreadPill.style.display = 'inline-block';
      } else {
        unreadPill.style.display = 'none';
      }
    }

    // Render notification list items
    if (listContainer) {
      const items = data.notifications || [];
      if (items.length === 0) {
        listContainer.innerHTML = `
          <div class="notification-empty-state">
            <div class="empty-icon"><i data-lucide="bell-off" aria-hidden="true"></i></div>
            <h4>No Notifications Yet</h4>
            <p>You're all caught up! New updates will appear here.</p>
          </div>
        `;
        return;
      }

      let html = '';
      items.forEach(n => {
        const isUnread = parseInt(n.is_read, 10) === 0;
        const iconHtml = getNotificationIcon(n.type);
        html += `
          <div class="notification-item ${isUnread ? 'unread' : 'read'}" 
               data-id="${n.id}" 
               data-link="${escapeHtml(n.link || '')}"
               data-ref-id="${escapeHtml(n.reference_id || '')}"
               data-ref-type="${escapeHtml(n.reference_type || '')}"
               data-type="${escapeHtml(n.type || '')}"
               onclick="handleNotificationClick(event, ${n.id}, '${escapeHtml(n.link || '')}', '${escapeHtml(n.reference_id || '')}', '${escapeHtml(n.reference_type || '')}', '${escapeHtml(n.type || '')}')"
               onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();handleNotificationClick(event, ${n.id}, '${escapeHtml(n.link || '')}', '${escapeHtml(n.reference_id || '')}', '${escapeHtml(n.reference_type || '')}', '${escapeHtml(n.type || '')}');}"
               role="button"
               tabindex="0">
            ${iconHtml}
            <div class="notif-content">
              <div class="notif-title">${escapeHtml(n.title)}</div>
              <div class="notif-message">${escapeHtml(n.message)}</div>
              <div class="notif-time">${escapeHtml(n.time_ago)} • ${escapeHtml(n.formatted_date || '')}</div>
            </div>
            ${isUnread ? '<span class="notification-unread-dot" title="Unread"></span>' : ''}
          </div>
        `;
      });
      listContainer.innerHTML = html;
      if (window.lucide && typeof window.lucide.createIcons === 'function') {
        window.lucide.createIcons();
      }
    }
  }

  window.toggleNotificationPanel = function(e) {
    if (e) {
      e.preventDefault();
      e.stopPropagation();
    }
    const notifPanel = document.getElementById('notificationDropdown');
    const settingsPanel = document.getElementById('settingsDropdown');

    if (settingsPanel) {
      settingsPanel.classList.remove('show');
    }

    if (notifPanel) {
      const isShowing = notifPanel.classList.toggle('show');
      if (isShowing) {
        window.loadNotifications();
      }
    }
  };

  window.closeNotificationPanel = function() {
    const notifPanel = document.getElementById('notificationDropdown');
    if (notifPanel) {
      notifPanel.classList.remove('show');
    }
  };

  window.handleNotificationClick = function(e, id, link, refId, refType, type) {
    if (e) e.stopPropagation();

    // Mark as read via API
    fetch('api/notification_api.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'mark_read', id: id })
    })
    .then(res => res.json())
    .then(data => {
      if (data.status === 'success') {
        const badge = document.getElementById('notificationBadge');
        if (badge) {
          if (data.unread_count > 0) {
            badge.textContent = data.unread_count > 99 ? '99+' : data.unread_count;
            badge.style.display = 'flex';
          } else {
            badge.style.display = 'none';
          }
        }
        const unreadPill = document.getElementById('notificationUnreadPill');
        if (unreadPill) {
          if (data.unread_count > 0) {
            unreadPill.textContent = `${data.unread_count} new`;
            unreadPill.style.display = 'inline-block';
          } else {
            unreadPill.style.display = 'none';
          }
        }
      }
    })
    .catch(() => {});

    // Update item visual in DOM immediately
    const itemEl = document.querySelector(`.notification-item[data-id="${id}"]`);
    if (itemEl && itemEl.classList.contains('unread')) {
      itemEl.classList.remove('unread');
      itemEl.classList.add('read');
      const dot = itemEl.querySelector('.notification-unread-dot');
      if (dot) dot.remove();

      // Decrement unread count badge in DOM immediately
      const badge = document.getElementById('notificationBadge');
      if (badge && badge.textContent) {
        let currentCount = parseInt(badge.textContent, 10) || 0;
        let newCount = Math.max(0, currentCount - 1);
        if (newCount > 0) {
          badge.textContent = newCount > 99 ? '99+' : newCount;
          badge.style.display = 'flex';
        } else {
          badge.style.display = 'none';
        }
        const unreadPill = document.getElementById('notificationUnreadPill');
        if (unreadPill) {
          if (newCount > 0) {
            unreadPill.textContent = `${newCount} new`;
            unreadPill.style.display = 'inline-block';
          } else {
            unreadPill.style.display = 'none';
          }
        }
      }
    }

    window.closeNotificationPanel();

    // Navigate to relevant section and trigger inspection modal
    // 1. Landlord Dashboard
    if (typeof switchSection === 'function') {
      if (type === 'payment' || refType === 'payment_submitted' || refType === 'payment_pending' || link === 'sectionPayments') {
        switchSection('sectionPayments', document.getElementById('navPaymentVerification'));
        if (refId) {
          if (typeof window.openPaymentDetailsById === 'function') {
            window.openPaymentDetailsById(refId);
          } else if (typeof openPaymentDetailsModal === 'function') {
            const pId = parseInt(refId, 10);
            const found = (window.allPaymentsData || []).find(p => parseInt(p.id, 10) === pId);
            if (found) {
              if (typeof switchPaymentTab === 'function') {
                switchPaymentTab(String(found.status || '').toLowerCase() === 'pending' ? 'pending' : 'history');
              }
              openPaymentDetailsModal(found);
            } else {
              fetch('api/payment_api.php?id=' + pId)
                .then(r => r.json())
                .then(res => {
                  if (res.status === 'success' && res.payment) {
                    if (typeof switchPaymentTab === 'function') {
                      switchPaymentTab(String(res.payment.status || '').toLowerCase() === 'pending' ? 'pending' : 'history');
                    }
                    openPaymentDetailsModal(res.payment);
                  }
                }).catch(() => {});
            }
          }
        }
        return;
      }

      if (type === 'maintenance' || refType === 'ticket_open' || refType === 'ticket_created' || link === 'sectionTickets') {
        switchSection('sectionTickets', document.getElementById('navMaintenanceTickets'));
        if (refId) {
          if (typeof window.openTicketDetailsById === 'function') {
            window.openTicketDetailsById(refId);
          } else if (typeof openTicketDetailsModal === 'function') {
            const tId = parseInt(refId, 10);
            const found = (window.allTicketsData || []).find(t => parseInt(t.id, 10) === tId);
            if (found) {
              openTicketDetailsModal(found);
            } else {
              fetch('api/ticket_api.php?id=' + tId)
                .then(r => r.json())
                .then(res => {
                  if (res.status === 'success' && res.ticket) {
                    openTicketDetailsModal(res.ticket);
                  }
                }).catch(() => {});
            }
          }
        }
        return;
      }

      if (type === 'report' || refType === 'report_submitted' || link === 'sectionReports') {
        switchSection('sectionReports', document.getElementById('navTenantReports'));
        if (refId && typeof window.openReportDetailsById === 'function') {
          window.openReportDetailsById(refId);
        }
        return;
      }

      if (link === 'sectionDirectory') switchSection('sectionDirectory', document.getElementById('navTenantDirectory'));
      else if (link === 'sectionProfile' && typeof openProfileView === 'function') openProfileView('accountInfo');
      else if (link) switchSection(link);
    }
    // 2. Tenant Portal
    else if (typeof switchTenantSection === 'function') {
      if (refType === 'unit_assignment' || link === 'tenantOverview') {
        switchTenantSection('tenantOverview', document.getElementById('navTenantOverview'));
      } else if (type === 'report' || String(refType || '').startsWith('report_') || link === 'tenantReport') {
        switchTenantSection('tenantReport', document.getElementById('navTenantReport'));
        if (typeof switchApprovalTab === 'function') switchApprovalTab('tracker');
        if (refId && typeof openTenantReportModal === 'function') {
          fetch('api/report_api.php?report_id=' + parseInt(refId, 10))
            .then(r => r.json())
            .then(res => {
              if (res.status === 'success' && res.report) {
                openTenantReportModal(res.report);
              }
            }).catch(() => {});
        }
      } else if (type === 'maintenance' || String(refType || '').startsWith('ticket_') || link === 'tenantMaintenance') {
        switchTenantSection('tenantMaintenance', document.getElementById('navTenantMaintenance'));
        if (typeof toggleMaintenanceTabs === 'function') toggleMaintenanceTabs('track');
        if (refId && typeof openTenantTicketModal === 'function') {
          fetch('api/ticket_api.php?id=' + parseInt(refId, 10))
            .then(r => r.json())
            .then(res => {
              if (res.status === 'success' && res.ticket) {
                openTenantTicketModal(res.ticket);
              }
            }).catch(() => {});
        }
      } else if (type === 'payment' || String(refType || '').startsWith('payment_') || refType === 'rent_configured' || link === 'tenantPayments') {
        switchTenantSection('tenantPayments', document.getElementById('navTenantPayments'));
        const openUploadTab = ['payment_overdue', 'payment_due_today', 'payment_upcoming', 'rent_configured'].includes(refType);
        if (typeof switchPaymentTab === 'function') {
          switchPaymentTab(openUploadTab ? 'upload' : 'tracker');
        }
        if (!openUploadTab && refId) {
          setTimeout(() => {
            const pRow = document.getElementById('tenant-payment-row-' + parseInt(refId, 10));
            if (pRow) {
              pRow.scrollIntoView({ behavior: 'smooth', block: 'center' });
              pRow.click();
            }
          }, 120);
        }
      } else if (link === 'tenantProfile' && typeof openProfileView === 'function') {
        openProfileView('accountInfo');
      } else if (link) {
        switchTenantSection(link);
      } else {
        switchTenantSection('tenantOverview', document.getElementById('navTenantOverview'));
      }
    } else if (typeof openProfileView === 'function') {
      openProfileView('accountInfo');
    }
  };

  window.markAllNotificationsAsRead = function(e) {
    if (e) {
      e.preventDefault();
      e.stopPropagation();
    }

    fetch('api/notification_api.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'mark_all_read' })
    })
    .then(res => res.json())
    .then(data => {
      if (data.status === 'success') {
        const badge = document.getElementById('notificationBadge');
        if (badge) badge.style.display = 'none';
        const unreadPill = document.getElementById('notificationUnreadPill');
        if (unreadPill) unreadPill.style.display = 'none';
        document.querySelectorAll('.notification-item.unread').forEach(el => {
          el.classList.remove('unread');
          el.classList.add('read');
          const dot = el.querySelector('.notification-unread-dot');
          if (dot) dot.remove();
        });
      }
    })
    .catch(err => console.error('Failed to mark all as read:', err));
  };

  // Close notifications when clicking outside
  document.addEventListener('click', function(e) {
    if (!e.target.closest('#headerNotificationBtn') && !e.target.closest('#notificationDropdown')) {
      window.closeNotificationPanel();
    }
  });

  // Initial load and periodic polling every 20 seconds
  document.addEventListener('DOMContentLoaded', function() {
    window.loadNotifications();
    setInterval(() => window.loadNotifications(true), 20000);
  });
})();
