"use client";
import { ISearchQuery } from "@/lib/api/admin/interfaces/SearchEngine";
import {
  Input,
  Button,
  Kbd,
  Modal,
  ModalBody,
  ModalContent,
  Switch,
  useDisclosure,
  cn,
} from "@heroui/react";
import { type ReactNode, useCallback, useEffect, useState } from "react";
import { GiMolecule } from "react-icons/gi";
import {
  MdBiotech,
  MdDataset,
  MdArrowForward,
  MdDraw,
  MdSearch,
  MdWaterDrop,
} from "react-icons/md";
import { PiAtomBold } from "react-icons/pi";
import RecentSearchList from "./components/recent";
import SearchListItems from "./components/list";
import KetcherModal from "./components/KetcherModal";
import { usePathname } from "next/navigation";
import { useIsCompactLayout } from "@/components/_core/layout/useIsCompactLayout";

/**
 * An onUpdate for motionProps: with it, framer-motion runs the animation
 * itself instead of handing it to the browser.
 */
function animateFrameByFrame(): void {}

/**
 * The search across MolMeDB: a dialog on a desktop; on a phone (the compact
 * layout) a screen of its own under the bottom bar, which stays in reach.
 */
export default function SearchEngine({
  isOpenSE = false,
  onClose = () => {},
  onOpen: onOpened = () => {},
}) {
  const {
    isOpen,
    onOpen,
    onClose: closeSearch,
    onOpenChange,
  } = useDisclosure();
  const isCompact = useIsCompactLayout();
  const pathname = usePathname();
  const [currentQuery, setCurrentQuery] = useState<ISearchQuery>({
    query: "",
    type: "Structures",
    structureMatch: "exact",
  });
  const [submittedQuery, setSubmittedQuery] = useState<ISearchQuery>({
    query: "",
    type: "Structures",
    structureMatch: "exact",
  });
  const [isSubmitted, setIsSubmitted] = useState(false);
  const [isStructureEditorOpen, setIsStructureEditorOpen] = useState(false);

  useEffect(() => {
    if (isOpenSE) {
      onOpen();
    } else {
      closeSearch();
    }
  }, [isOpenSE]);

  // Opened from the keyboard (Ctrl+K) too: whoever opens it knows.
  useEffect(() => {
    if (isOpen) onOpened();
  }, [isOpen]);

  // Another page, from a result or the bottom bar, is shown without it.
  useEffect(() => {
    closeSearch();
    setIsStructureEditorOpen(false);
  }, [pathname]);

  const submitQuery = (query?: ISearchQuery) => {
    if (query == undefined) {
      query = currentQuery;
    }

    const normalizedQuery = query.query.trim();

    if (normalizedQuery == "") {
      setIsSubmitted(false);
      return;
    }

    const submitted = {
      ...query,
      query: normalizedQuery,
    };

    setCurrentQuery(submitted);
    setSubmittedQuery(submitted);
    setIsSubmitted(true);
  };

  //////////////////////
  // Keydown handlers //
  //////////////////////
  const keyDownHandler = useCallback(
    (event: KeyboardEvent) => {
      if (isStructureEditorOpen) {
        return;
      }

      if ((event.ctrlKey || event.metaKey) && event.key === "k" && !isOpen) {
        // Whoever shows the search learns of it in the same render, before
        // the dialog hides the rest of the page from a screen reader.
        onOpened();
        onOpen();
      }

      if (isOpen && event.key === "Escape") {
        onClose();
      }

      if (isOpen && event.key === "Enter") {
        submitQuery();
      }
    },
    [isOpen, currentQuery, isStructureEditorOpen],
  );

  useEffect(() => {
    window.addEventListener("keydown", keyDownHandler);
    return () => window.removeEventListener("keydown", keyDownHandler);
  }, [keyDownHandler]);

  useEffect(() => {
    if (!isOpen) onClose();
  }, [isOpen]);

  useEffect(() => {
    if (currentQuery.query == "") submitQuery();
  }, [currentQuery.query]);

  //////////////////////
  /// Search groups ////
  //////////////////////
  const searchGroups: {
    key: ISearchQuery["type"];
    title: string;
    placeholder: string;
    icon: ReactNode;
  }[] = [
    {
      key: "Structures",
      title: "Structures",
      placeholder: "Name, identifier, SMILES, ...",
      icon: <GiMolecule size={18} />,
    },
    {
      key: "Membranes",
      title: "Membranes",
      placeholder: "Membrane name, category, ...",
      icon: <MdWaterDrop size={18} />,
    },
    {
      key: "Methods",
      title: "Methods",
      placeholder: "Method name, category, ...",
      icon: <MdBiotech size={18} />,
    },
    {
      key: "Proteins",
      title: "Proteins",
      placeholder: "Uniprot ID, name, ...",
      icon: <PiAtomBold size={18} />,
    },
    {
      key: "Datasets",
      title: "Datasets",
      placeholder: "Author, title, DOI, ...",
      icon: <MdDataset size={18} />,
    },
  ];

  const selectedGroup = searchGroups.find(
    (group) => group.key === currentQuery.type,
  );

  function searchDrawnStructure(smiles: string) {
    submitQuery({
      query: smiles,
      type: "Structures",
      isDrawnStructure: true,
      structureMatch: currentQuery.structureMatch ?? "exact",
    });
    setIsStructureEditorOpen(false);
  }

  function setStructureMatch(includeSubstructures: boolean) {
    const query: ISearchQuery = {
      ...currentQuery,
      structureMatch: includeSubstructures ? "substructure" : "exact",
    };

    setCurrentQuery(query);

    if (isSubmitted && query.query.trim() !== "") {
      submitQuery(query);
    }
  }

  return (
    <>
      <Modal
        data-search-engine
        isOpen={isOpen}
        onOpenChange={onOpenChange}
        scrollBehavior={isCompact ? "normal" : "outside"}
        isDismissable={false}
        // A phone's search fills the screen: nothing to dim around it.
        backdrop={isCompact ? "transparent" : "opaque"}
        size={isCompact ? "full" : "3xl"}
        placement={isCompact ? "top" : "top-center"}
        classNames={{
          base: "bg-white dark:bg-background-dark",
          backdrop: "bg-background/40 backdrop-blur-sm",
          body: cn(
            "p-0",
            isCompact && "flex-1 overflow-y-auto overscroll-contain",
          ),
          closeButton: cn(
            "text-foreground-500 hover:bg-default-100 dark:hover:bg-background-dark-2",
            isCompact
              ? "right-2 top-[max(0.5rem,env(safe-area-inset-top))] z-20"
              : "top-4 right-4",
          ),
        }}
        motionProps={{
          // On a phone, driven frame by frame instead of by the browser:
          // framer-motion ends a browser-driven fade one frame before it sets
          // the final opacity, so the page under the search flashes through.
          onUpdate: isCompact ? animateFrameByFrame : undefined,
          variants: {
            enter: {
              y: isCompact ? 0 : 20,
              opacity: 1,
              transition: {
                duration: isCompact ? 0.2 : 0.5,
                ease: "easeOut",
              },
            },
            exit: {
              y: isCompact ? 0 : -20,
              opacity: 0,
              transition: {
                duration: isCompact ? 0.15 : 0.3,
                ease: "easeIn",
              },
            },
          },
        }}
      >
        <ModalContent
          className={cn(
            "overflow-hidden bg-white dark:bg-background-dark",
            !isCompact && "border border-default-200 shadow-2xl",
          )}
        >
          {(onClose) => (
            <>
              <ModalBody>
                <div className="flex flex-col">
                  {/* On a phone the query and its options stay in view as the results scroll. */}
                  <div className="sticky top-0 z-10 border-b border-default-200 bg-white dark:bg-background-dark lg:static lg:border-b-0">
                    <div className="px-4 pr-14 pt-[max(0.75rem,env(safe-area-inset-top))] lg:border-b lg:border-default-200 lg:px-8 lg:py-6 lg:pr-14">
                      <div className="flex min-w-0 flex-col gap-1 py-1 lg:py-4">
                        <div className="flex items-center gap-2 text-base font-semibold text-foreground lg:text-lg">
                          <MdSearch size={22} />
                          <span>Search</span>
                        </div>
                        <p className="hidden text-sm text-foreground-500 lg:block">
                          Find records across MolMeDB. Supported results can be
                          added directly to the Downloader.
                        </p>
                      </div>
                    </div>

                    <div className="flex flex-col gap-3 px-4 pb-3 pt-2 lg:gap-6 lg:px-8 lg:pb-0 lg:pt-6">
                      <div className="flex gap-2">
                        <Input
                          type="text"
                          autoFocus
                          size="lg"
                          enterKeyHint="search"
                          value={currentQuery.query}
                          onChange={(e) =>
                            setCurrentQuery({
                              ...currentQuery,
                              query: e.target.value,
                              isDrawnStructure: false,
                            })
                          }
                          placeholder={selectedGroup?.placeholder}
                          aria-label="Search query"
                          labelPlacement="outside"
                          startContent={
                            <MdSearch
                              size={24}
                              className="text-default-400 pointer-events-none flex-shrink-0"
                            />
                          }
                          endContent={
                            <button
                              type="button"
                              className="flex items-center text-foreground-500"
                              onClick={() => submitQuery()}
                              aria-label="Submit search"
                            >
                              <Kbd
                                className="hidden lg:inline-flex"
                                keys={["enter"]}
                              ></Kbd>
                              <MdArrowForward className="lg:hidden" size={22} />
                            </button>
                          }
                          classNames={{
                            inputWrapper:
                              "h-12 rounded-lg border border-default-200 bg-default-100 px-2 shadow-none data-[hover=true]:bg-default-100 group-data-[focus=true]:bg-white dark:bg-background-dark-2 dark:group-data-[focus=true]:bg-background-dark-2 lg:h-14",
                            input: "text-[16px] font-sans lg:text-md",
                          }}
                        />
                        {currentQuery.type === "Structures" ? (
                          <Button
                            aria-label="Draw structure"
                            className="h-12 min-w-12 shrink-0 px-3 lg:h-14 lg:px-4"
                            color="secondary"
                            startContent={<MdDraw size={20} />}
                            variant="flat"
                            onPress={() => setIsStructureEditorOpen(true)}
                          >
                            <span className="hidden sm:inline">
                              Draw structure
                            </span>
                          </Button>
                        ) : null}
                      </div>

                      {currentQuery.type === "Structures" ? (
                        <div className="flex flex-row items-center justify-between gap-3 rounded-lg border border-default-200 bg-default-50 px-3 py-2 dark:bg-background-dark-2 lg:gap-4 lg:px-4 lg:py-3">
                          <div className="flex min-w-0 flex-col gap-0.5">
                            <span className="text-sm font-medium text-foreground">
                              Include substructure matches
                            </span>
                            <span className="hidden text-xs text-foreground-500 sm:block">
                              Return molecules containing the entered or drawn
                              structure.
                            </span>
                          </div>
                          <Switch
                            aria-label="Include substructure matches"
                            color="primary"
                            isSelected={
                              currentQuery.structureMatch === "substructure"
                            }
                            onValueChange={setStructureMatch}
                            size="sm"
                          />
                        </div>
                      ) : null}

                      {/* A row of chips to swipe on a phone, a grid on a desktop. */}
                      <div
                        role="group"
                        aria-label="Search in"
                        className="-mx-4 -my-1 flex gap-2 overflow-x-auto px-4 py-1 [scrollbar-width:none] lg:my-0 lg:mx-0 lg:grid lg:grid-cols-5 lg:rounded-lg lg:bg-default-50 lg:p-2 lg:dark:bg-background-dark-2"
                      >
                        {searchGroups.map((group) => {
                          const isSelected = currentQuery.type === group.key;

                          return (
                            <Button
                              key={group.key}
                              size="md"
                              aria-pressed={isSelected}
                              variant={isSelected ? "solid" : "flat"}
                              color={isSelected ? "primary" : "default"}
                              startContent={group.icon}
                              className={cn(
                                "h-9 shrink-0 rounded-full px-4 text-sm font-medium lg:h-10 lg:justify-start lg:rounded-md",
                                isSelected
                                  ? "shadow-sm"
                                  : "bg-default-100 text-foreground-600 dark:bg-background-dark-2 lg:bg-white lg:dark:bg-background-dark",
                              )}
                              onPress={() =>
                                setCurrentQuery({
                                  ...currentQuery,
                                  type: group.key,
                                  isDrawnStructure: false,
                                })
                              }
                            >
                              {group.title}
                            </Button>
                          );
                        })}
                      </div>
                    </div>
                  </div>

                  {/* On a phone the bottom bar floats over the end of the results. */}
                  <div className="px-4 pb-[calc(var(--mobile-bottom-nav-space,0px)+1rem)] pt-4 lg:px-8 lg:pb-8 lg:pt-6">
                    <div className="min-h-48 pb-4">
                      <div className={cn(isSubmitted && "hidden")}>
                        <RecentSearchList
                          onSubmitQuery={submitQuery}
                          submittedQuery={submittedQuery}
                        />
                      </div>
                      <div className={cn(!isSubmitted && "hidden")}>
                        <SearchListItems
                          searchOptions={submittedQuery}
                          onRecordOpen={onClose}
                        />
                      </div>
                    </div>
                  </div>
                </div>
              </ModalBody>
            </>
          )}
        </ModalContent>
      </Modal>
      <KetcherModal
        isOpen={isStructureEditorOpen}
        onClose={() => setIsStructureEditorOpen(false)}
        onSearch={searchDrawnStructure}
      />
    </>
  );
}
