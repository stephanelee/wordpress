-- One bounded page of physical cache keys or fields from a selected hash.
local root = KEYS[1]
local cursor, offset, hash = ARGV[1], tonumber(ARGV[2]), ARGV[3]
local limit, preview = 16, 256
local function owned(key)
    return key == root or key:sub(1, #root + 1) == root .. ':'
end
if hash ~= '' and not owned(hash) then
    return redis.error_reply('Invalid Orchard Object Cache hash')
end
if hash ~= '' and redis.call('TYPE', hash).ok ~= 'hash' then
    return {'0', 0, {}}
end

local rows = {}
for batch = 1, 8 do
    local page, step
    if hash == '' then
        page = redis.call('SCAN', cursor, 'MATCH', root .. '*', 'COUNT', limit)
        step = 1
    else
        page = redis.call('HSCAN', hash, cursor, 'COUNT', limit)
        step = 2
    end
    local items = page[2]
    for i = offset * step + 1, #items, step do
        if #rows == limit then
            return {cursor, (i - 1) / step, rows}
        end
        local name = items[i]
        local kind, value, size
        if hash ~= '' then
            kind, value = 'field', items[i + 1]
            size = #value
        elseif owned(name) then
            kind = redis.call('TYPE', name).ok
            if kind == 'string' then
                value = redis.call('GETRANGE', name, 0, preview)
                size = #value
            elseif kind == 'hash' then
                value = tostring(redis.call('HLEN', name))
            end
        end
        if kind then
            -- Orchard Object Cache's hash names are short. Only send a clickable name when complete.
            local target = (kind == 'hash' and #name <= 512) and name or ''
            local label = #name > 512 and (name:sub(1,512) .. '…') or name
            rows[#rows + 1] = {label, kind, (value or ''):sub(1, preview), (size or 0) > preview and 1 or 0, target}
        end
    end
    cursor, offset = page[1], 0
    if cursor == '0' or #rows == limit then break end
end
return {cursor, offset, rows}
