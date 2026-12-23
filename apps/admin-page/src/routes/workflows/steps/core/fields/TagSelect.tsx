import { useEffect, useRef, useState } from 'react';
import { Check, Plus, Search, X } from 'lucide-react';
import { __, sprintf } from '@wordpress/i18n';

import { cn } from '@/lib/utils';
import { Button } from '@/components/ui/button';
import { ComboboxBadge } from '@/components/ui/combobox';
import { Command, CommandEmpty, CommandGroup, CommandItem, CommandList } from '@/components/ui/command';
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/components/ui/input-group';
import { Popover, PopoverAnchor, PopoverContent } from '@/components/ui/popover';
import { useSearchLabels, useSearchOptions } from './searchSelect.query';
import { useCreateTag, type TagRef } from './tags.query';

const DEBOUNCE_MS = 250;

/** The name a key reads as: the tag's current name, its saved name while that loads, "(deleted)" when the server has none. */
function useTagName(key: string, saved: string) {
  const labels = useSearchLabels('tag', key ? [key] : []);
  const found = labels.data?.find((item) => item.value === key)?.label;
  if (!key) return '';
  if (found) return found;
  if (!labels.isSuccess || labels.isPlaceholderData) return saved || key;
  return sprintf(
    /* translators: %s: a tag's name or key */ __('%s (deleted)', 'yaymatik-automation-for-woocommerce'),
    saved || key,
  );
}

/** One tag, picked from the server's list or made from what was typed ("Create “…”"). Stores the key; a rename never breaks it. */
export function TagSelect({
  id,
  value,
  onChange,
  invalid,
}: {
  id: string;
  value: TagRef;
  onChange: (value: TagRef) => void;
  invalid: boolean;
}) {
  const [open, setOpen] = useState(false);
  // cmdk marks the row it highlights as selected; it starts on the chosen tag each time the list opens.
  const [active, setActive] = useState('');
  const show = () => {
    if (!open) setActive(value.key);
    setOpen(true);
  };
  const [typed, setTyped] = useState('');
  const [term, setTerm] = useState('');
  useEffect(() => {
    const timer = setTimeout(() => setTerm(typed.trim()), DEBOUNCE_MS);
    return () => clearTimeout(timer);
  }, [typed]);

  const search = useSearchOptions('tag', term, open);
  const create = useCreateTag();
  const current = useTagName(value.key, value.name);
  const options = [
    ...new Map(search.data?.pages.flatMap((page) => page.items).map((item) => [item.value, item])).values(),
  ];
  const wanted = typed.trim().replace(/\s+/g, ' ');
  // The server finds an existing tag in any case or spacing; the row only offers a name the list doesn't show.
  const offerCreate = wanted !== '' && !options.some((option) => option.label.toLowerCase() === wanted.toLowerCase());

  const pick = (next: TagRef) => {
    onChange(next);
    setTyped('');
    setOpen(false);
  };
  const createTyped = () =>
    create.mutate(wanted, {
      onSuccess: (tag) => pick(tag),
    });

  const clear = () => {
    onChange({ key: '', name: '' });
    input.current?.focus();
  };

  const anchor = useRef<HTMLDivElement>(null);
  const input = useRef<HTMLInputElement>(null);

  return (
    <div className="flex flex-col gap-1">
      <Command
        shouldFilter={false}
        loop
        value={active}
        onValueChange={setActive}
        className="overflow-visible bg-transparent"
      >
        <Popover open={open} onOpenChange={setOpen}>
          <PopoverAnchor asChild>
            <InputGroup
              ref={anchor}
              aria-invalid={invalid}
              className="h-auto min-h-9 cursor-text"
              onClick={() => input.current?.focus()}
            >
              <div className="my-1 flex flex-1 flex-wrap items-center gap-1 ps-1">
                {current && (
                  <ComboboxBadge>
                    <span className="max-w-60 truncate">{current}</span>
                    <Button
                      variant="ghost"
                      size="icon-sm"
                      className="text-muted-foreground hover:text-destructive size-4 rounded-xs p-0"
                      aria-label={__('Remove tag', 'yaymatik-automation-for-woocommerce')}
                      onClick={(event) => {
                        event.stopPropagation();
                        clear();
                      }}
                    >
                      <X aria-hidden className="size-3.5 stroke-[2.5px]" />
                    </Button>
                  </ComboboxBadge>
                )}
                <InputGroupInput
                  ref={input}
                  id={id}
                  role="combobox"
                  aria-expanded={open}
                  aria-autocomplete="list"
                  aria-invalid={invalid}
                  className="min-w-20 pl-1"
                  placeholder={__('Search or create a tag', 'yaymatik-automation-for-woocommerce')}
                  value={typed}
                  onChange={(event) => {
                    setTyped(event.target.value);
                    show();
                  }}
                  onFocus={show}
                  onKeyDown={(event) => {
                    if (event.key === 'Escape') setOpen(false);
                    else if (event.key === 'Backspace' && !typed && value.key) clear();
                    else if (!open && event.key === 'ArrowDown') show();
                  }}
                />
              </div>
              <InputGroupAddon align="inline-end">
                <Search aria-hidden />
              </InputGroupAddon>
            </InputGroup>
          </PopoverAnchor>
          <PopoverContent
            className="w-(--radix-popover-trigger-width) p-0"
            align="start"
            onOpenAutoFocus={(event) => event.preventDefault()}
            onInteractOutside={(event) => {
              if (anchor.current?.contains(event.target as Node)) event.preventDefault();
            }}
          >
            <CommandList>
              {!search.isPending && !search.isError && !offerCreate && (
                <CommandEmpty>{__('No tags found.', 'yaymatik-automation-for-woocommerce')}</CommandEmpty>
              )}
              {search.isError && (
                <div className="flex flex-col items-center gap-1 p-3 text-sm">
                  {__('Couldn’t load the list.', 'yaymatik-automation-for-woocommerce')}
                  <Button variant="ghost" size="sm" onClick={() => void search.refetch()}>
                    {__('Try again', 'yaymatik-automation-for-woocommerce')}
                  </Button>
                </div>
              )}
              <CommandGroup>
                {offerCreate && (
                  <CommandItem value="__create" disabled={create.isPending} onSelect={createTyped}>
                    <Plus aria-hidden />
                    <span className="min-w-0 flex-1 truncate">
                      {sprintf(
                        /* translators: %s: the tag name the user typed */ __(
                          'Create “%s”',
                          'yaymatik-automation-for-woocommerce',
                        ),
                        wanted,
                      )}
                    </span>
                  </CommandItem>
                )}
                {options.map((option) => (
                  <CommandItem
                    key={option.value}
                    value={option.value}
                    data-chosen={option.value === value.key}
                    onSelect={() => pick({ key: option.value, name: option.label })}
                  >
                    <span className="min-w-0 flex-1 truncate">{option.label}</span>
                    <Check aria-hidden className={cn('size-4', option.value !== value.key && 'invisible')} />
                  </CommandItem>
                ))}
              </CommandGroup>
              {search.hasNextPage && (
                <Button
                  variant="link"
                  size="sm"
                  className="h-auto w-full p-1.5 text-xs"
                  disabled={search.isFetchingNextPage}
                  onClick={() => void search.fetchNextPage()}
                >
                  {__('Load more', 'yaymatik-automation-for-woocommerce')}
                </Button>
              )}
            </CommandList>
          </PopoverContent>
        </Popover>
      </Command>
      {create.isError && (
        <p className="text-destructive text-[13px]" role="alert">
          {create.error.message}
        </p>
      )}
    </div>
  );
}
