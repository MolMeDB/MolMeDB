import IFile from "./File";

export default interface IPublication {
  id: number;
  identifier: IPublicationIdentifier;
  citation?: string;
  title?: string;
  doi?: string;
  journal?: string;
  volume?: string;
  issue?: string;
  page?: string;
  year?: number;
  authors: IPublicationAuthor[];
  stats?: {
    passive_interactions?: number;
    active_interactions?: number;
    membranes?: number;
    methods?: number;
    datasets?: number;
    authors?: number;
    dataset_passive_interactions?: number;
    dataset_active_interactions?: number;
  };
  datasets?: IFile[];
}

export interface IPublicationIdentifier {
  value?: string;
  source?: string;
  source_name?: string;
}

export interface IPublicationAuthor {
  first_name?: string;
  last_name?: string;
  full_name?: string;
  affiliation?: string;
}

export type PublicationLookupOption = {
  provider: "europe_pmc";
  /** PubMed ID, or DOI for publications without one (preprints). */
  reference: string;
  pmid?: string | null;
  doi?: string | null;
  identifier_source?: string | null;
  citation?: string | null;
  title?: string | null;
  journal?: string | null;
  year?: number | string | null;
  is_local?: boolean;
};