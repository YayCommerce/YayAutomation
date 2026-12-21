import { useEffect, useRef, useState } from 'react';
import { Plus, Search } from 'lucide-react';
import { __, sprintf } from '@wordpress/i18n';

import { Button } from '@/components/ui/button';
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

  const anchor = useRef<HTMLDivElement>(null);

  return (
    <div className="flex flex-col gap-1">
      <Command shouldFilter={false} loop className="overflow-visible bg-transparent">
        <Popover open={open} onOpenChange={setOpen}>
          <PopoverAnchor asChild>
            <InputGroup ref={anchor} aria-invalid={invalid}>
              <InputGroupInput
                id={id}
                role="combobox"
                aria-expanded={open}
                aria-autocomplete="list"
                aria-invalid={invalid}
                placeholder={current || __('Search or create a tag', 'yaymatik-automation-for-woocommerce')}
                className={current ? 'placeholder:text-foreground' : undefined}
                value={typed}
                onChange={(event) => {
                  setTyped(event.target.value);
                  setOpen(true);
                }}
                onFocus={() => setOpen(true)}
                onKeyDown={(event) => {
                  if (event.key === 'Escape') setOpen(false);
                  else if (!open && event.key === 'ArrowDown') setOpen(true);
                }}
              />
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
                    onSelect={() => pick({ key: option.value, name: option.label })}
                  >
                    <span className="min-w-0 flex-1 truncate">{option.label}</span>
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
