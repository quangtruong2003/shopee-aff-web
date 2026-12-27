param(
    [Parameter(Mandatory=$true)][ValidateSet('status','generate','prune','reload')][string]$Action,
    [Parameter(Mandatory=$true)][int]$ProcessId,
    [string]$ProductUrl = '',
    [string]$SubIdsJson = '[]',
    [string]$SubIdsBase64 = ''
)

$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName UIAutomationClient
Add-Type -AssemblyName UIAutomationTypes
Add-Type @'
using System;
using System.Collections.Generic;
using System.Runtime.InteropServices;
using System.Text;

public class ShopeeChromeWindows {
    public delegate bool EnumProc(IntPtr hWnd, IntPtr lParam);
    [DllImport("user32.dll")] public static extern bool EnumChildWindows(IntPtr parent, EnumProc proc, IntPtr lParam);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] public static extern int GetClassName(IntPtr hWnd, StringBuilder sb, int max);

    public static IntPtr[] FindRenderers(IntPtr top) {
        var found = new List<IntPtr>();
        EnumChildWindows(top, (h, l) => {
            var sb = new StringBuilder(128);
            GetClassName(h, sb, sb.Capacity);
            if (sb.ToString() == "Chrome_RenderWidgetHostHWND") found.Add(h);
            return true;
        }, IntPtr.Zero);
        return found.ToArray();
    }
}
'@

function Get-ChromeRoot([int]$procId) {
    $p = Get-Process -Id $procId -ErrorAction Stop
    $p.Refresh()
    if ($p.MainWindowHandle -eq 0) { throw 'chrome_window_missing' }
    return $p.MainWindowHandle
}

function Get-RendererRoot([int]$procId) {
    $top = Get-ChromeRoot $procId
    $renderers = [ShopeeChromeWindows]::FindRenderers([IntPtr]$top)
    if (-not $renderers -or $renderers.Length -eq 0) { throw 'chrome_renderer_missing' }
    $url = Get-AddressUrl $procId
    if ($url -and $url -notmatch '^[a-z]+://') { $url = 'https://' + $url }
    $candidates = @()
    foreach ($h in $renderers) {
        $root = [System.Windows.Automation.AutomationElement]::FromHandle($h)
        $all = $root.FindAll([System.Windows.Automation.TreeScope]::Descendants, [System.Windows.Automation.Condition]::TrueCondition)
        $names = @()
        foreach ($e in $all) { if ($e.Current.Name) { $names += [string]$e.Current.Name } }
        $candidates += [pscustomobject]@{ Root = $root; Count = $all.Count; Names = $names }
    }
    $match = $null
    if ($url -match '/offer/custom_link') {
        $match = $candidates | Where-Object { $_.Names -match '^If you wish to convert' } | Select-Object -First 1
    } elseif ($url -match '/account_setting') {
        $match = $candidates | Where-Object { $_.Names -contains 'Account Setting' -or $_.Names -contains 'Affiliate ID' } | Select-Object -First 1
    } elseif ($url -match '^https://affiliate\.shopee\.vn/?($|\?)' -or $url -match '/dashboard' -or $url -match '/open_api/|/offer/product|/report') {
        $match = $candidates | Where-Object { $_.Names -contains 'Custom Link' -or $_.Names -contains 'Dashboard' } | Select-Object -First 1
    } elseif ($url -match '/buyer/login' -or $url -match '^https://shopee\.vn') {
        $match = $candidates | Where-Object { $_.Names -contains 'Log In' -or $_.Names -match '^(Log In|LOG IN)$' } | Select-Object -First 1
    }
    if (-not $match) { $match = $candidates | Where-Object { $_.Count -gt 5 } | Select-Object -First 1 }
    if (-not $match) { $match = $candidates[0] }
    return $match.Root
}

function Get-AddressUrl([int]$procId) {
    $top = Get-ChromeRoot $procId
    $root = [System.Windows.Automation.AutomationElement]::FromHandle([IntPtr]$top)
    $cond = New-Object System.Windows.Automation.PropertyCondition([System.Windows.Automation.AutomationElement]::ControlTypeProperty, [System.Windows.Automation.ControlType]::Edit)
    $edits = $root.FindAll([System.Windows.Automation.TreeScope]::Descendants, $cond)
    foreach ($e in $edits) {
        if ($e.Current.Name -eq 'Address and search bar' -or $e.Current.AutomationId -eq 'view_1012') {
            try { return [string]$e.GetCurrentPattern([System.Windows.Automation.ValuePattern]::Pattern).Current.Value } catch {}
        }
    }
    return ''
}

function Get-Value([System.Windows.Automation.AutomationElement]$el) {
    try { return [string]$el.GetCurrentPattern([System.Windows.Automation.ValuePattern]::Pattern).Current.Value } catch { return $null }
}

function Find-Element($root, [string]$controlType, [string]$nameRegex, [string]$autoId = '') {
    $ct = switch ($controlType) {
        'Edit' { [System.Windows.Automation.ControlType]::Edit }
        'Button' { [System.Windows.Automation.ControlType]::Button }
        'Hyperlink' { [System.Windows.Automation.ControlType]::Hyperlink }
        'MenuItem' { [System.Windows.Automation.ControlType]::MenuItem }
        default { throw 'unsupported_control_type' }
    }
    $cond = New-Object System.Windows.Automation.PropertyCondition([System.Windows.Automation.AutomationElement]::ControlTypeProperty, $ct)
    $nodes = $root.FindAll([System.Windows.Automation.TreeScope]::Descendants, $cond)
    foreach ($e in $nodes) {
        $c = $e.Current
        if ($autoId -ne '' -and $c.AutomationId -ne $autoId) { continue }
        if ($nameRegex -ne '' -and $c.Name -notmatch $nameRegex) { continue }
        return $e
    }
    return $null
}

function Invoke-Element($el) {
    $el.GetCurrentPattern([System.Windows.Automation.InvokePattern]::Pattern).Invoke()
}

function Invoke-BrowserReload([int]$procId) {
    $top = Get-ChromeRoot $procId
    $topRoot = [System.Windows.Automation.AutomationElement]::FromHandle([IntPtr]$top)
    $cond = New-Object System.Windows.Automation.PropertyCondition([System.Windows.Automation.AutomationElement]::ControlTypeProperty, [System.Windows.Automation.ControlType]::Button)
    $buttons = $topRoot.FindAll([System.Windows.Automation.TreeScope]::Descendants, $cond)
    foreach ($button in $buttons) {
        if ($button.Current.Name -eq 'Reload') {
            Invoke-Element $button
            return $true
        }
    }
    return $false
}

function Get-TabElements($root) {
    $cond = New-Object System.Windows.Automation.PropertyCondition([System.Windows.Automation.AutomationElement]::ControlTypeProperty, [System.Windows.Automation.ControlType]::TabItem)
    return @($root.FindAll([System.Windows.Automation.TreeScope]::Descendants, $cond))
}

function Get-TabRuntimeKey($tab) {
    return ($tab.GetRuntimeId() -join '.')
}

function Test-BlankTab($tab) {
    $name = ([string]$tab.Current.Name).Trim()
    return ($name -match '^(about:blank|new tab|chrome)(\s|$)')
}

function Close-ExtraTabs([int]$procId) {
    $top = Get-ChromeRoot $procId
    $root = [System.Windows.Automation.AutomationElement]::FromHandle([IntPtr]$top)
    $tabs = @(Get-TabElements $root)
    if ($tabs.Count -le 1) { return @{ ok = $true; closed = 0; remaining = $tabs.Count } }
    $selected = $null
    $anyTarget = $null
    foreach ($tab in $tabs) {
        $isSelected = $false
        try { $isSelected = [bool]$tab.GetCurrentPattern([System.Windows.Automation.SelectionItemPattern]::Pattern).Current.IsSelected } catch {}
        if ($isSelected) { $selected = $tab }
        if (-not (Test-BlankTab $tab) -and $null -eq $anyTarget) { $anyTarget = $tab }
    }
    $target = $selected
    if ($null -eq $target) { $target = $anyTarget }
    if ($null -eq $target) { $target = $tabs[0] }
    try { $target.GetCurrentPattern([System.Windows.Automation.SelectionItemPattern]::Pattern).Select() } catch {}
    $targetKey = Get-TabRuntimeKey $target
    $closed = 0
    for ($pass = 0; $pass -lt 16; $pass++) {
        $current = @(Get-TabElements $root)
        if ($current.Count -le 1) { break }
        $extra = $current | Where-Object { (Get-TabRuntimeKey $_) -ne $targetKey } | Select-Object -First 1
        if ($null -eq $extra) { break }
        $close = $null
        try {
            $cond = New-Object System.Windows.Automation.PropertyCondition([System.Windows.Automation.AutomationElement]::ControlTypeProperty, [System.Windows.Automation.ControlType]::Button)
            $buttons = @($extra.FindAll([System.Windows.Automation.TreeScope]::Descendants, $cond))
            $close = $buttons | Where-Object { $_.Current.Name -eq 'Close' } | Select-Object -First 1
        } catch {}
        if ($null -eq $close) {
            Start-Sleep -Milliseconds 200
            continue
        }
        try {
            $close.GetCurrentPattern([System.Windows.Automation.InvokePattern]::Pattern).Invoke()
            $closed++
        } catch {
            Start-Sleep -Milliseconds 200
            continue
        }
        $deadline = (Get-Date).AddMilliseconds(1500)
        while ((Get-Date) -lt $deadline) {
            Start-Sleep -Milliseconds 100
            if (@(Get-TabElements $root).Count -lt $current.Count) { break }
        }
    }
    $remaining = @(Get-TabElements $root).Count
    return @{ ok = ($remaining -le 1); closed = $closed; remaining = $remaining }
}

function Set-ElementValue($el, [string]$value) {
    $el.GetCurrentPattern([System.Windows.Automation.ValuePattern]::Pattern).SetValue($value)
}

function Find-ShortLinks($root) {
    $all = $root.FindAll([System.Windows.Automation.TreeScope]::Descendants, [System.Windows.Automation.Condition]::TrueCondition)
    $found = @()
    foreach ($e in $all) {
        $c = $e.Current
        $val = Get-Value $e
        foreach ($candidate in @([string]$c.Name, [string]$val)) {
            if ($candidate -match '^https://s\.shopee\.vn/[A-Za-z0-9]+$') { $found += $candidate }
        }
    }
    return @($found | Select-Object -Unique)
}

try {
    if ($Action -eq 'prune') {
        Close-ExtraTabs $ProcessId | ConvertTo-Json -Compress
        exit 0
    }

    if ($Action -eq 'reload') {
        @{ ok = [bool](Invoke-BrowserReload $ProcessId) } | ConvertTo-Json -Compress
        exit 0
    }

    if ($Action -eq 'status') {
        try { Close-ExtraTabs $ProcessId | Out-Null } catch {}
        $url = Get-AddressUrl $ProcessId
        if ($url -and $url -notmatch '^[a-z]+://') { $url = 'https://' + $url }
        $renderer = Get-RendererRoot $ProcessId
        $all = $renderer.FindAll([System.Windows.Automation.TreeScope]::Descendants, [System.Windows.Automation.Condition]::TrueCondition)
        $names = @()
        foreach ($e in $all) { if ($e.Current.Name) { $names += [string]$e.Current.Name } }
        $joined = ($names -join "`n")
        $login = ($url -match '/buyer/login') -or (($url -match '^https://shopee\.vn') -and ($joined -match '(?m)^Log In$'))
        $rendered = ($joined -match 'If you wish to convert') -or ($joined -match '(?m)^Custom Link$') -or ($joined -match '(?m)^Account Setting$') -or ($joined -match '(?m)^Dashboard$')
        $state = if ($login) { 'login_required' } elseif ($url -match '^https://affiliate\.shopee\.vn/' -and $rendered) { 'ready' } elseif ($url -match '^https://affiliate\.shopee\.vn/') { 'loading' } else { 'login_required' }
        @{ ok = ($state -eq 'ready'); state = $state; url = $url } | ConvertTo-Json -Compress
        exit 0
    }

    if ($Action -eq 'generate') {
        if ([string]::IsNullOrWhiteSpace($ProductUrl)) { throw 'product_url_required' }
        if ($SubIdsBase64 -ne '') {
            $SubIdsJson = [System.Text.Encoding]::UTF8.GetString([System.Convert]::FromBase64String($SubIdsBase64))
        }
        $parsedSubIds = $SubIdsJson | ConvertFrom-Json
        $subIds = @()
        foreach ($item in $parsedSubIds) { $subIds += [string]$item }
        if ($subIds.Count -ne 5) { throw 'sub_ids_required' }
        try { Close-ExtraTabs $ProcessId | Out-Null } catch {}
        $renderer = Get-RendererRoot $ProcessId
        $textarea = Find-Element $renderer 'Edit' '^If you wish to convert'
        if (-not $textarea) {
            $customLink = Find-Element $renderer 'Hyperlink' '^Custom Link$'
            if (-not $customLink) { throw ('custom_link_menu_missing:' + (Get-AddressUrl $ProcessId)) }
            Invoke-Element $customLink
            $deadline = (Get-Date).AddSeconds(12)
            while ((Get-Date) -lt $deadline) {
                Start-Sleep -Milliseconds 500
                $renderer = Get-RendererRoot $ProcessId
                $textarea = Find-Element $renderer 'Edit' '^If you wish to convert'
                if ($textarea) { break }
            }
        }
        if (-not $textarea) { throw 'custom_link_form_missing' }
        $existingSlots = @()
        for ($i = 1; $i -le 5; $i++) {
            $slot = Find-Element $renderer 'Edit' '' ("customLink_sub_id$i")
            if ($slot) { $existingSlots += [string](Get-Value $slot) }
        }
        $needsReload = ([string](Get-Value $textarea) -ne '') -or (($existingSlots -join '') -ne '')
        if ($needsReload) {
            if (-not (Invoke-BrowserReload $ProcessId)) { throw 'reload_button_missing' }
            $deadline = (Get-Date).AddSeconds(15)
            $textarea = $null
            while ((Get-Date) -lt $deadline) {
                Start-Sleep -Milliseconds 500
                $renderer = Get-RendererRoot $ProcessId
                $textarea = Find-Element $renderer 'Edit' '^If you wish to convert'
                if (-not $textarea) { continue }
                $empty = ([string](Get-Value $textarea) -eq '')
                for ($i = 1; $i -le 5; $i++) {
                    $slot = Find-Element $renderer 'Edit' '' ("customLink_sub_id$i")
                    if (-not $slot -or [string](Get-Value $slot) -ne '') { $empty = $false }
                }
                if ($empty) { break }
            }
            if (-not $textarea) { throw 'custom_link_form_missing_after_reload' }
        }
        for ($attempt = 1; $attempt -le 3; $attempt++) {
            Set-ElementValue $textarea $ProductUrl
            Start-Sleep -Milliseconds 200
            if ((Get-Value $textarea) -eq $ProductUrl) { break }
            if ($attempt -eq 3) { throw 'product_url_changed' }
        }
        for ($i = 1; $i -le 5; $i++) {
            $slot = Find-Element $renderer 'Edit' '' ("customLink_sub_id$i")
            if (-not $slot) { throw "sub_id_${i}_missing" }
            for ($attempt = 1; $attempt -le 3; $attempt++) {
                Set-ElementValue $slot ([string]$subIds[$i - 1])
                Start-Sleep -Milliseconds 200
                if ((Get-Value $slot) -eq [string]$subIds[$i - 1]) { break }
                if ($attempt -eq 3) { throw "sub_id_${i}_changed" }
            }
        }
        Start-Sleep -Milliseconds 300
        if ((Get-Value $textarea) -ne $ProductUrl) { throw 'product_url_changed' }
        for ($i = 1; $i -le 5; $i++) {
            $slot = Find-Element $renderer 'Edit' '' ("customLink_sub_id$i")
            if ((Get-Value $slot) -ne [string]$subIds[$i - 1]) { throw "sub_id_${i}_changed" }
        }
        $button = Find-Element $renderer 'Button' '^Get Link$'
        if (-not $button) { throw 'get_link_button_missing' }
        $before = @(Find-ShortLinks $renderer)
        Invoke-Element $button
        $deadline = (Get-Date).AddSeconds(15)
        $fresh = @()
        while ((Get-Date) -lt $deadline) {
            Start-Sleep -Milliseconds 500
            $renderer = Get-RendererRoot $ProcessId
            $now = @(Find-ShortLinks $renderer)
            $fresh = @($now | Where-Object { $before -notcontains $_ })
            if ($fresh.Count -gt 0) { break }
        }
        if ($fresh.Count -eq 0) { throw 'no_result' }
        if ($fresh.Count -gt 1) { throw 'ambiguous_result' }
        @{ ok = $true; short_link = [string]$fresh[0] } | ConvertTo-Json -Compress
        exit 0
    }
} catch {
    @{ ok = $false; error = [string]$_.Exception.Message } | ConvertTo-Json -Compress
    exit 0
}
