# WebAdmin browser acceptance

**2026-12-24 · All five browser findings passed retest** on test-signed
4.0.202 with Linux 7.4.0 and Alpine 3.23.8. These were private QEMU builds.

## Router service access and DNS forwarding

On 2026-12-24 the automated Chrome checks passed on private full build
4.0.209. At 390 × 844 the DNS form rejected enabling forwarding without
a trusted interface. A valid draft retained the chosen interface and both
IPv4 and IPv6 upstream addresses. From Firewall, the browser added a UDP
service permission, edited the client address and deleted the last entry.
The populated table fit the mobile page and the editor kept Firewall active.
Discarding the shared draft restored the disabled DNS setting. The separate
[three-VM checks](release-blockers.md#three-vm-network-checks) exercise Apply
and the resulting traffic.

## Retest results for 4.0.202

The [optional Chromium checks](release-blockers.md#optional-chromium-checks)
passed on the full and reduced images. The reduced image showed 11 sidebar
destinations, with VPN and Load Balancer absent. Chrome 157 connected
directly to each guest over HTTPS using its self-signed public key in a
temporary browser profile. The full image also passed the following checks.

| Finding | Verified behavior |
|---|---|
| Live routing table | The connected route and both static routes appeared. IPv4 `198.51.100.0/24` via `192.168.56.2` showed metric 17 and on-link IPv6 `2001:db8:4::/64` showed metric 29. Both survived cancelling and discarding subsequent edits. |
| Timeout feedback | Leaving the ACL and port forward unconfirmed for 60 seconds removed both. The page reported that the previous configuration was restored. Reload cleared the notice. Confirmation, cancellation from another session and draft discard all produced distinct results without a false timeout. |
| Page identity | All 13 sidebar destinations displayed the expected heading, browser title and active link. Nested editors highlighted the parent section. |
| Form validation | All nine name and hostname fields rejected invalid input and accepted valid hyphenated input. This included both certificate names after initializing a disposable OpenVPN PKI. Chrome logged no pattern errors. |
| Mobile layout | All 13 pages fit at 320 × 568, 390 × 844, 768 × 1024 and 1280 × 800 CSS pixels. Scrolling to the Network and Services actions kept the page and headings in place. The routing table also scrolled by keyboard. |

The HTTPS login returned the HSTS header and the browser received a Secure,
HttpOnly, SameSite=Strict session cookie. Public certificate trust and browser
enforcement of HSTS on later visits still need a normally trusted hostname.

The full 4.0.202 image passed `make release-gate` with Chromium enabled,
91 PHPUnit tests and the standalone suites. The QEMU checks included
ISO and USB installs, unattended rollback, an upgrade from 4.0.200, recovery
from a failed upgrade trial, and a rescue reset followed by backup restore.
The reduced 4.0.202 image received the browser checks only.

## Test setup

Use a disposable BIOS QEMU guest, an empty 8 GiB virtio disk, a private
signing key for the test only and two isolated NICs. Install from the ISO,
remove it, enroll locally and allow the management client from the console.
Keep the console available during Apply. Use a private browser profile.

## Original findings and reproduction steps

The original run used commit `d0642ef894a8` with VPN and HAProxy enabled
and .NET off. It covered the 4.0.199 installer and an upgrade to 4.0.200
from the same source. The embedded browser rejected the guest certificate
with `ERR_CERT_AUTHORITY_INVALID`. That run used a loopback-only HTTP relay
that verified the certificate upstream. The 4.0.202 retest used no relay.

1. **Live routes are missing.** On a fresh install compare Network → Live
   Routing Table with `/sbin/ip -j -4 route show table main` at the console.
   The guest reported `10.0.2.0/24` on `eth0` with metric 1002. WebAdmin
   displayed “No live routes found” even after adding static routes.
   In a separate diagnostic build, changing just the command in
   [Network::getRoutes()](../rootfs/opt/coyote/lib/Coyote/System/Network.php)
   from `ip` to `/sbin/ip` restored the connected route. It also displayed
   `198.51.100.0/24` via `10.0.2.2` with metric 17 and on-link
   `2001:db8:4::/64` with metric 29 after Apply. The packaged `/bin/ip`
   is BusyBox and lacks JSON output. The fix uses `/sbin/ip` explicitly.
2. **Timeout looks like success.** Stage an ACL and a restricted TCP + UDP
   port forward. Apply from the Apply Configuration page and let 60 seconds
   expire. Both entries disappeared, but the refreshed page said “All changes
   have been applied and saved.” The [status view](../rootfs/opt/coyote/webadmin/templates/pages/apply.php)
   now uses a neutral message when idle. The watchdog records only the
   expired transaction ID after a successful rollback so WebAdmin can
   notify sessions that saw the trial.
3. **Incorrect headings and navigation.** Visit all 13 sidebar destinations.
   Eleven displayed “Dashboard” as the main heading on a different page.
   Only Tools used a page-specific browser title. Only DHCP, Apply
   Configuration and Tools highlighted their sidebar link. The
   [layout](../rootfs/opt/coyote/webadmin/templates/layout/main.php) now
   reads `$pageTitle` and `$page` after rendering the page template.
4. **Some names skip browser validation.** Submit a new ACL, WireGuard
   interface, HAProxy backend or frontend, or save the system hostname.
   Chromium reported invalid HTML `pattern` expressions containing unescaped
   hyphens in character classes. Entering `9bad` for an ACL reached the
   server, which correctly rejected it. Literal hyphens are now escaped
   in all affected HTML patterns.
5. **Phone layout overflows.** Open every sidebar destination at 390 × 844
   CSS pixels. Navigation opened and closed correctly. With the saved test
   configuration, document widths were 480 on Dashboard, 847 on Network,
   594 on Services and 680 on Certificates. Network interface actions were
   offscreen. The grid now shrinks to fit and the wide tables scroll
   inside their own containers.

## Original workflow coverage

These checks describe the original run. The 4.0.202 browser retest focused
on the five findings above.

| Area | Steps and observations |
|---|---|
| Login and account | Reject invalid credentials. Rotate the password with a pending hostname change. Verify sign-out, old password rejection, new password acceptance and preserved draft. After logout, protected pages redirect to login. |
| Network | Set `eth1` to `192.168.56.1/24` with secondary `192.168.57.1/24` and VLAN 42. Dismiss Apply once, then apply and confirm. Check both addresses and the VLAN link after reboot. |
| Routes | Save IPv4 and IPv6 routes. Change the IPv4 metric and remove IPv6, then cancel during the countdown. Check both original entries and the original metric in the editor. Delete both routes, confirm and reopen the empty editor. |
| DHCP and services | Enable DHCP on `eth1` for `192.168.56.50` through `.150`. Add, edit and remove the final reservation, applying and reopening each time. Stop and start dnsmasq. Verify running state and the saved range after upgrade. |
| Firewall and NAT | Create an ACL with a TCP rule. Check the live rule preview and saved fields. Restrict a TCP + UDP forward by source and interface. Verify that both changes disappear on timeout. |
| VPN and load balancing | Switch IPsec authentication and OpenVPN mode. Generate WireGuard peer keys and save the peer in a draft. Add and remove a backend server row, save a backend and select it for a frontend. Discard the shared draft and check the counts return to zero. |
| Certificates | Upload a disposable server certificate, compare its SHA-256 fingerprint with OpenSSL, verify activation fails without its private key and delete it. |
| Backup and restore | Create a backup before rotating the password. Apply a hostname change. Stage and confirm the earlier backup. Check the original hostname and sign in with the newer password. Delete the backup. |
| Firmware | Reject a small archive and a mismatched sidecar name. Stage a valid signed upload, cancel the reboot and discard. Restage and apply. Check new and previous boot files against the builds, sign in after upgrade, reboot from System and verify the trial marker cleared and the new version persisted. |
| Tools | Check IPv4 `192.168.56.70/26` gives network `.64`, broadcast `.127` and 62 usable hosts. Check IPv6 `2001:db8:1:2::42/48` gives `2001:db8:1::/48`. Verify five generated passwords each have 24 characters. |

The runs covered one browser engine with emulated phone viewports.
Repeat on physical devices and other supported browsers.
The [three-VM checks](release-blockers.md#three-vm-network-checks) cover
DHCP leases, packet forwarding, VPN traffic, load balancing and certificate
replacement. Keep the [manual checks](release-blockers.md#manual-p1-checks-on-installed-guests)
for additional installed-system workflows.
