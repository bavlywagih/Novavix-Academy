(function () {
    'use strict';

    var root = document.querySelector('[data-invoice]');
    var button = document.querySelector('[data-invoice-export]');
    if (!root || !button) return;

    var data;
    try {
        data = JSON.parse(root.getAttribute('data-invoice') || '{}');
    } catch (e) {
        data = null;
    }
    var labels = (data && data.labels) || {};
    var errorLabel = root.getAttribute('data-invoice-error') || 'تعذّر إنشاء صورة الفاتورة.';
    var busy = false;

    function drawRounded(ctx, x, y, w, h, r) {
        var rr = Math.min(r, w / 2, h / 2);
        ctx.beginPath();
        ctx.moveTo(x + rr, y);
        ctx.arcTo(x + w, y, x + w, y + h, rr);
        ctx.arcTo(x + w, y + h, x, y + h, rr);
        ctx.arcTo(x, y + h, x, y, rr);
        ctx.arcTo(x, y, x + w, y, rr);
        ctx.closePath();
    }

    function wrapLines(ctx, text, maxWidth) {
        var value = String(text || '').replace(/\s+/g, ' ').trim();
        if (value === '') return [''];
        var words = value.split(' ');
        var lines = [];
        var current = '';
        for (var i = 0; i < words.length; i++) {
            var candidate = current === '' ? words[i] : current + ' ' + words[i];
            if (ctx.measureText(candidate).width <= maxWidth || current === '') {
                if (ctx.measureText(candidate).width > maxWidth && current === '') {
                    // Single very long token: break by characters.
                    var chunk = '';
                    for (var c = 0; c < words[i].length; c++) {
                        var next = chunk + words[i][c];
                        if (ctx.measureText(next).width > maxWidth && chunk !== '') {
                            lines.push(chunk);
                            chunk = words[i][c];
                        } else {
                            chunk = next;
                        }
                    }
                    current = chunk;
                } else {
                    current = candidate;
                }
            } else {
                lines.push(current);
                current = words[i];
            }
        }
        if (current !== '') lines.push(current);
        return lines.length ? lines : [''];
    }

    function drawText(ctx, text, x, y, options) {
        options = options || {};
        ctx.save();
        ctx.font = options.font || '400 18px Rubik, "Segoe UI", Tahoma, Arial, sans-serif';
        ctx.fillStyle = options.color || '#111827';
        ctx.direction = options.dir || 'rtl';
        ctx.textAlign = options.align || 'right';
        ctx.textBaseline = 'alphabetic';
        ctx.fillText(String(text == null ? '' : text), x, y);
        ctx.restore();
        return y;
    }

    function renderCanvas() {
        var width = 900;
        var pad = 48;
        var fontFamily = 'Rubik, "Segoe UI", Tahoma, Arial, sans-serif';
        var probe = document.createElement('canvas').getContext('2d');
        if (!probe) return null;
        probe.font = '400 18px ' + fontFamily;

        var contentWidth = width - pad * 2;
        var courseLines = wrapLines(probe, data.course || '', contentWidth - 200);
        var customerLines = wrapLines(probe, data.customer || '', 360);
        var emailLines = wrapLines(probe, data.email || '', 360);
        var methodLines = wrapLines(probe, data.method || '', 280);

        var rows = [
            [labels.number || 'رقم الطلب', data.number || '', 'ltr'],
            [labels.status || 'حالة الدفع', data.status || '', 'rtl'],
            [labels.created || 'تاريخ الطلب', data.created_at || '', 'ltr']
        ];
        if (data.paid_at) rows.push([labels.paid || 'تاريخ الدفع', data.paid_at, 'ltr']);
        if (data.coupon_code) rows.push([labels.coupon || 'الكوبون', data.coupon_code, 'ltr']);
        if (data.discount) rows.push([labels.discount || 'الخصم', '- ' + data.discount, 'rtl']);

        var headerH = 132;
        var customerH = 34 + Math.max(1, customerLines.length, emailLines.length) * 26 + 16;
        var courseH = 40 + courseLines.length * 28 + 18;
        var detailsH = rows.length * 38 + 16;
        var totalH = 96;
        var footerH = 64;
        var height = headerH + 28 + customerH + courseH + detailsH + totalH + footerH + 34;

        var scale = 2;
        var canvas = document.createElement('canvas');
        canvas.width = width * scale;
        canvas.height = Math.ceil(height) * scale;
        var ctx = canvas.getContext('2d');
        if (!ctx) return null;
        ctx.scale(scale, scale);

        // Page background
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, width, height);
        // Top accent bar
        var grad = ctx.createLinearGradient(0, 0, width, 0);
        grad.addColorStop(0, '#8B5CF6');
        grad.addColorStop(1, '#22D3EE');
        ctx.fillStyle = grad;
        ctx.fillRect(0, 0, width, 8);

        var y = 44;

        // Brand mark on the right
        var markSize = 56;
        var markX = width - pad - markSize;
        var markGrad = ctx.createLinearGradient(markX, 24, markX + markSize, 24 + markSize);
        markGrad.addColorStop(0, '#8B5CF6');
        markGrad.addColorStop(1, '#22D3EE');
        ctx.save();
        drawRounded(ctx, markX, 24, markSize, markSize, 14);
        ctx.fillStyle = markGrad;
        ctx.fill();
        ctx.fillStyle = '#ffffff';
        ctx.font = '800 30px ' + fontFamily;
        ctx.direction = 'ltr';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText('N', markX + markSize / 2, 24 + markSize / 2 + 1);
        ctx.restore();

        drawText(ctx, 'NOVAVIX', markX - 14, 52, {
            font: '800 26px ' + fontFamily, dir: 'ltr', align: 'right', color: '#111827'
        });
        drawText(ctx, 'ACADEMY', markX - 14, 72, {
            font: '600 13px ' + fontFamily, dir: 'ltr', align: 'right', color: '#6b7280'
        });

        // Invoice title on the left
        drawText(ctx, labels.title || 'فاتورة', pad, 54, {
            font: '800 30px ' + fontFamily, align: 'left', dir: 'rtl', color: '#111827'
        });
        drawText(ctx, (labels.date || 'تاريخ الفاتورة') + ': ' + (data.created_at || ''), pad, 82, {
            font: '400 15px ' + fontFamily, align: 'left', dir: 'rtl', color: '#6b7280'
        });

        y = headerH;
        ctx.strokeStyle = '#e5e7eb';
        ctx.lineWidth = 1;
        ctx.beginPath();
        ctx.moveTo(pad, y);
        ctx.lineTo(width - pad, y);
        ctx.stroke();
        y += 30;

        // Customer block (right)
        drawText(ctx, labels.customer || 'العميل', width - pad, y + 6, {
            font: '700 15px ' + fontFamily, color: '#6b7280'
        });
        var cy = y + 34;
        customerLines.forEach(function (line) {
            drawText(ctx, line, width - pad, cy, { font: '700 20px ' + fontFamily, color: '#111827' });
            cy += 26;
        });
        emailLines.forEach(function (line) {
            drawText(ctx, line, width - pad, cy, { font: '400 15px ' + fontFamily, color: '#6b7280', dir: 'ltr', align: 'right' });
            cy += 24;
        });

        // Order number block (left)
        drawText(ctx, labels.number || 'رقم الطلب', pad, y + 6, {
            font: '700 15px ' + fontFamily, color: '#6b7280', align: 'left'
        });
        drawText(ctx, data.number || '', pad, y + 38, {
            font: '800 24px ' + fontFamily, color: '#111827', dir: 'ltr', align: 'left'
        });

        y += customerH + 12;

        // Course / items block
        ctx.fillStyle = '#f8fafc';
        drawRounded(ctx, pad, y, contentWidth, courseH, 14);
        ctx.fill();
        ctx.strokeStyle = '#e5e7eb';
        ctx.stroke();
        var blockY = y + 34;
        drawText(ctx, labels.course || 'الكورس', width - pad - 22, blockY, {
            font: '700 15px ' + fontFamily, color: '#6b7280'
        });
        drawText(ctx, data.amount || '', width - pad - 22, blockY, {
            font: '800 20px ' + fontFamily, color: '#111827', dir: 'ltr', align: 'right'
        });
        var linY = blockY + 30;
        courseLines.forEach(function (line) {
            drawText(ctx, line, width - pad - 22, linY, {
                font: '600 21px ' + fontFamily, color: '#111827'
            });
            linY += 28;
        });
        y += courseH + 22;

        // Details rows
        rows.forEach(function (row) {
            drawText(ctx, row[0], width - pad, y + 24, {
                font: '600 16px ' + fontFamily, color: '#6b7280'
            });
            var isLtr = row[2] === 'ltr';
            drawText(ctx, row[1], pad, y + 24, {
                font: '700 17px ' + fontFamily,
                color: row[0] === (labels.discount || 'الخصم') ? '#047857' : '#111827',
                dir: isLtr ? 'ltr' : 'rtl',
                align: isLtr ? 'left' : 'left'
            });
            y += 38;
            ctx.strokeStyle = '#f1f5f9';
            ctx.beginPath();
            ctx.moveTo(pad, y - 8);
            ctx.lineTo(width - pad, y - 8);
            ctx.stroke();
        });

        y += 14;

        // Total bar
        var totalGrad = ctx.createLinearGradient(pad, y, width - pad, y);
        totalGrad.addColorStop(0, 'rgba(139,92,246,0.12)');
        totalGrad.addColorStop(1, 'rgba(34,211,238,0.12)');
        ctx.fillStyle = totalGrad;
        drawRounded(ctx, pad, y, contentWidth, 72, 14);
        ctx.fill();
        ctx.strokeStyle = 'rgba(139,92,246,0.35)';
        ctx.stroke();
        drawText(ctx, labels.total || 'الإجمالي', width - pad - 22, y + 45, {
            font: '800 22px ' + fontFamily, color: '#111827'
        });
        drawText(ctx, data.amount || '', pad + 22, y + 45, {
            font: '800 26px ' + fontFamily, color: '#4c1d95', dir: 'ltr', align: 'left'
        });
        y += 72 + 30;

        // Footer
        ctx.strokeStyle = '#e5e7eb';
        ctx.beginPath();
        ctx.moveTo(pad, y);
        ctx.lineTo(width - pad, y);
        ctx.stroke();
        var footerText = labels.footer || 'شكرًا لتعاملكم مع نوفافيكس أكاديمي.';
        drawText(ctx, footerText, width / 2, y + 32, {
            font: '400 15px ' + fontFamily, color: '#6b7280', align: 'center'
        });

        return canvas;
    }

    function download(canvas) {
        var safeNumber = String((data && data.number) || 'order').replace(/[^A-Za-z0-9_-]+/g, '-').replace(/^-+|-+$/g, '') || 'order';
        var filename = 'novavix-invoice-' + safeNumber + '.png';
        var finish = function (blob) {
            var url = URL.createObjectURL(blob);
            var link = document.createElement('a');
            link.href = url;
            link.download = filename;
            document.body.appendChild(link);
            link.click();
            link.remove();
            setTimeout(function () { URL.revokeObjectURL(url); }, 4000);
        };
        if (canvas.toBlob) {
            canvas.toBlob(function (blob) {
                if (!blob) {
                    try { finish(dataUrlToBlob(canvas.toDataURL('image/png'))); } catch (e) { window.alert(errorLabel); }
                    return;
                }
                finish(blob);
            }, 'image/png');
        } else {
            try { finish(dataUrlToBlob(canvas.toDataURL('image/png'))); } catch (e) { window.alert(errorLabel); }
        }
    }

    function dataUrlToBlob(dataUrl) {
        var parts = dataUrl.split(',');
        var byteString = atob(parts[1]);
        var bytes = new Uint8Array(byteString.length);
        for (var i = 0; i < byteString.length; i++) bytes[i] = byteString.charCodeAt(i);
        return new Blob([bytes], { type: 'image/png' });
    }

    button.addEventListener('click', function () {
        if (busy) return;
        if (!data || !data.number) {
            window.alert(errorLabel);
            return;
        }
        busy = true;
        var original = button.innerHTML;
        button.disabled = true;
        var run = function () {
            try {
                var canvas = renderCanvas();
                if (!canvas) {
                    window.alert(errorLabel);
                    return;
                }
                download(canvas);
            } catch (e) {
                window.alert(errorLabel);
            }
        };
        var ready = (document.fonts && document.fonts.ready) ? document.fonts.ready : Promise.resolve();
        ready.then(run).catch(run).then(function () {
            busy = false;
            button.disabled = false;
            button.innerHTML = original;
        });
    });
})();
