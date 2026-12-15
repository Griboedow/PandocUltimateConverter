-- Resolve cross-page wikilinks against the actual IDs assigned by Pandoc.
-- Only synthetic chapter headings carry the marker from buildCombinedWikitext.
local function normalize(s)
    return (s:gsub('[ _]+', '_'))
end

function Pandoc(doc)
    local targets, owners = {}, {}
    local page
    for i, block in ipairs(doc.blocks) do
        if block.t == 'Header' then
            local inlines = block.content
            local title = normalize(pandoc.utils.stringify(inlines))
            if block.level == 1 and #inlines >= 2
                and inlines[1].t == 'RawInline' and inlines[1].text == '<span class="puc-page">'
                and inlines[2].t == 'RawInline' and inlines[2].text == '</span>' then
                inlines:remove(1)
                inlines:remove(1)
                block.content = inlines
                doc.blocks[i] = block
                page = title
                targets[page] = block.identifier
            elseif page then
                -- If a section title repeats, MediaWiki's unnumbered link goes to the first.
                local key = page .. '#' .. title
                targets[key] = targets[key] or block.identifier
            end
        end
        owners[i] = page
    end

    local function resolve(link)
        -- Newer Pandoc readers mark wikilinks with a class and use the label
        -- as the title. Older readers put the marker in the title itself.
        if link.title ~= 'wikilink' and not link.classes:includes('wikilink') then return end
        local key = normalize(link.target:gsub('^:', ''))
        if key:sub(1, 1) == '#' and page then key = page .. key end
        local id = targets[key]
        if id and id ~= '' then
            link.target = '#' .. id
            link.title = ''
            return link
        end
    end
    for i, block in ipairs(doc.blocks) do
        page = owners[i]
        doc.blocks[i] = block:walk({ Link = resolve })
    end
    if FORMAT ~= 'rtf' then return doc end

    -- Pandoc's RTF writer emits fragment URLs but no heading bookmarks.
    -- Use short ASCII names: page IDs may contain punctuation or Unicode that
    -- is unsuitable for an RTF bookmark. The map also keeps colliding titles
    -- distinct after Pandoc has assigned their actual unique identifiers.
    local bookmarks, count = {}, 0
    doc = doc:walk({ Header = function(header)
        local id = header.identifier
        if id == '' or bookmarks[id] then return end
        count = count + 1
        local name = 'puc_bookmark_' .. count
        bookmarks[id] = name
        local content = header.content
        content:insert(1, pandoc.RawInline('rtf', '{\\*\\bkmkstart ' .. name .. '}'))
        content:insert(pandoc.RawInline('rtf', '{\\*\\bkmkend ' .. name .. '}'))
        header.content = content
        return header
    end })
    return doc:walk({ Link = function(link)
        if link.target:sub(1, 1) ~= '#' then return end
        local name = bookmarks[link.target:sub(2)]
        if not name then return end
        -- Retain the original inlines so bold/italic labels, images and Unicode
        -- still pass through Pandoc's RTF writer. Only the field is raw RTF.
        local content = link.content
        content:insert(1, pandoc.RawInline('rtf',
            '{\\field{\\*\\fldinst{HYPERLINK \\\\l "' .. name .. '"}}{\\fldrslt{\\ul '))
        content:insert(pandoc.RawInline('rtf', '}}}'))
        return content
    end })
end
