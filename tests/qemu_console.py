"""Drive the unmodified BIOS installer and tty1 through QEMU's local monitor."""

import json
import os
import re
import socket
import subprocess
import time
from contextlib import contextmanager, suppress


def acceleration():
    if os.access('/dev/kvm', os.R_OK | os.W_OK):
        return ['-accel', 'kvm', '-cpu', 'host']
    return ['-accel', 'tcg', '-cpu', 'max']


@contextmanager
def boot(disk, *, media=None, network=True, links=()):
    """One boot per process. The caller owns a private directory and raw disk."""
    args = [
        'qemu-system-x86_64', '-machine', 'pc', '-m', '1024', '-smp', '2',
        '-display', 'none', '-serial', 'none', '-qmp', 'stdio', '-no-reboot',
        '-drive', 'if=none,id=target,file=disk.raw,format=raw',
        '-device', 'virtio-blk-pci,drive=target,bootindex=2',
    ]
    args += acceleration()
    if network:
        # Let QEMU allocate a private loopback port. Restrict guest egress.
        args += ['-nic', 'user,model=virtio-net-pci,restrict=on,hostfwd=tcp:127.0.0.1:0-:443']
    else:
        args += ['-nic', 'none']
    for index, link in enumerate(links, 1):
        args += ['-netdev', f'socket,id=link{index},fd={link.fileno()}',
                 '-device', f'virtio-net-pci,netdev=link{index},mac=52:54:00:00:01:{index:02x}']
    if media:
        (disk.parent / 'media').symlink_to(media.resolve())
        args += ['-drive', 'if=none,id=install,file=media,format=raw,readonly=on']
        if media.suffix == '.iso':
            args += ['-device', 'ide-cd,drive=install,bootindex=1']
        else:
            args += ['-device', 'qemu-xhci', '-device', 'usb-storage,drive=install,bootindex=1']

    host, guest = socket.socketpair()
    with host, guest:
        host.settimeout(15)
        fds = [link.fileno() for link in links]
        with subprocess.Popen(args, cwd=disk.parent, stdin=guest, stdout=guest, pass_fds=fds) as proc:
            guest.close()
            try:
                with host.makefile('rb') as reader:
                    yield Console(proc, disk.parent, host, reader)
            finally:
                if proc.poll() is None:
                    proc.terminate()
                    with suppress(subprocess.TimeoutExpired):
                        proc.wait(5)
                    if proc.poll() is None:
                        proc.kill()


class Console:
    def __init__(self, process, directory, host, reader):
        self.process = process
        self.screen_file = directory / 'screen.bin'
        self.host, self.reader = host, reader
        self.sensitive = False
        if 'QMP' not in self.read():
            raise RuntimeError('Missing QMP greeting')
        self.command('qmp_capabilities')

    def read(self):
        line = self.reader.readline()
        if not line:
            raise RuntimeError('QEMU exited unexpectedly')
        return json.loads(line)

    def command(self, name, **args):
        msg = json.dumps({'execute': name, 'arguments': args})
        self.host.sendall((msg + '\n').encode())
        while True:
            reply = self.read()
            if 'error' in reply:
                raise RuntimeError(reply['error']['desc'])
            if 'return' in reply:
                return reply['return']

    def monitor(self, command):
        return self.command('human-monitor-command', **{'command-line': command})

    def https(self):
        info = self.monitor('info usernet')
        match = re.search(r'TCP\[HOST_FORWARD\]\s+\d+\s+127\.0\.0\.1\s+(\d+)\s+\S+\s+443\b', info)
        if not match:
            raise RuntimeError('Could not locate private HTTPS port')
        return 'https://127.0.0.1:' + match[1]

    def screen(self):
        # The Linux VGA console scrolls by moving the start of the visible
        # 80x25 window. Reading all of video RAM can match a stale prompt.
        def register(port):
            return int(self.monitor(f'i /b {port}').split('=')[-1], 16)

        self.command('stop')
        try:
            index = register('0x3d4')
            try:
                self.monitor('o /b 0x3d4 12')
                start = register('0x3d5') << 8
                self.monitor('o /b 0x3d4 13')
                start |= register('0x3d5')
            finally:
                self.monitor(f'o /b 0x3d4 {index}')
            self.command('pmemsave', val=0xb8000, size=32768, filename=self.screen_file.name)
        finally:
            self.command('cont')
        cells = self.screen_file.read_bytes()[::2]
        start %= len(cells)
        text = (cells + cells)[start:start + 2000].decode('cp437').replace('\0', ' ')
        return '\n'.join(text[i:i + 80].rstrip() for i in range(0, len(text), 80))

    def expect(self, prompt, timeout=90):
        end = time.monotonic() + timeout
        while True:
            screen = self.screen()
            if prompt in screen:
                return screen
            if time.monotonic() >= end:
                details = '' if self.sensitive else '\n' + screen
                raise RuntimeError(f'Timed out waiting for {prompt!r}{details}')
            time.sleep(0.2)

    def key(self, key):
        self.command('send-key', keys=[{'type': 'qcode', 'data': key}], **{'hold-time': 15})
        time.sleep(0.04)

    def line(self, text=''):
        names = {'.': 'dot', '-': 'minus', '/': 'slash', ' ': 'spc'}
        for char in text:
            self.key(names.get(char, char))
        self.key('ret')

    def wait_reboot(self, timeout=90):
        if self.process.wait(timeout) != 0:
            raise RuntimeError('QEMU failed during reboot')
